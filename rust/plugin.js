// M3U Editor JS API 2.1. Only the host knows how to read or patch the EPG cache.
const PAGE = 100;
const INVENTORY_PAGE = 1000;
const MAX_LOOKUPS = 75;
const RUN_MS = 26 * 60 * 1000;
const CACHE_KEYS = Array.from({length: 128}, (_, i) => `tmdb-v1:${i}`);
const RESUME_KEY = 'epg-resume-v1';
const MAX_RESUME_ROWS = 2000;
const DAY = 86400;
const text = v => typeof v === 'string' ? v.trim() : '';
const list = v => Array.isArray(v) ? v : [];
const id = v => (typeof v === 'number' || /^\d+$/.test(text(v))) && Number.isSafeInteger(Number(v)) && Number(v) > 0 ? Number(v) : null;
const ids = v => [...new Set((Array.isArray(v) ? v : [v]).map(id).filter(Boolean))];
const flag = (s, key, fallback = true) => s[key] == null ? fallback : [true, 1, '1', 'true'].includes(s[key]);
const result = (ctx, status, message, data) => ({...ctx.failure(message, data), status});
class Stopped extends Error {}
class BudgetReached extends Stopped {}

function lockRun(ctx, work) {
  const user = id(ctx.user?.id);
  if (!user) return ctx.failure('An execution user is required.');
  const lock = `epg-enrichment:user:${user}`;
  try {
    ctx.heartbeat(0, 'Checking EPG enrichment scope.');
    if (!ctx.locks.acquire(lock)) return result(ctx, 'busy', 'EPG enrichment or cache clearing already in progress.');
    try { return work(); }
    finally { ctx.locks.release(lock); }
  } catch (e) {
    if (e?.name === 'PluginCancelled') throw e;
    return ctx.failure(e instanceof Stopped ? e.message : 'The editor could not complete EPG enrichment. Check plugin permissions and guide availability, then retry.');
  }
}

function cache(ctx) {
  // Use fixed, user-scoped keys so clearing doesn't need a host key enumeration API.
  // Store full query keys within a bucket; a bucket collision cannot reuse another result.
  const buckets = new Map(), dirty = new Set();
  const live = entries => list(entries).filter(e => Array.isArray(e) && e.length === 3 && e[1] > Date.now());
  function bucket(key) {
    let n = 0;
    for (let i = 0; i < key.length; i++) n = (Math.imul(n, 31) + key.charCodeAt(i)) | 0;
    const name = CACHE_KEYS[(n >>> 0) % CACHE_KEYS.length];
    if (!buckets.has(name)) buckets.set(name, live(ctx.store.get(name)));
    return name;
  }
  return {
    get(key) { return buckets.get(bucket(key)).find(row => row[0] === key)?.[2]; },
    put(key, value, ttl) {
      const entry = [key, Date.now() + ttl * 1000, value];
      // Host values are capped at 256 KB. This conservative JS-character cap also allows UTF-8.
      if (JSON.stringify(entry).length > 16000) return;
      const name = bucket(key);
      const keep = [entry, ...buckets.get(name).filter(row => row[0] !== key)].slice(0, 100);
      while (JSON.stringify(keep).length > 80000) keep.pop();
      buckets.set(name, keep);
      dirty.add(name);
    },
    save() {
      if (!ctx.dryRun && dirty.size) {
        ctx.store.setMany(Object.fromEntries([...dirty].map(key => [key, buckets.get(key)])), {ttl: 14 * DAY});
      }
      dirty.clear();
    },
    count() { return Object.values(ctx.store.getMany(CACHE_KEYS)).reduce((count, items) => count + live(items).length, 0); },
  };
}

function progress(ctx, started, percent, message) {
  if (Date.now() - started > RUN_MS) throw new BudgetReached('Run time budget reached. Rerun to continue.');
  ctx.heartbeat(percent == null ? {message} : {progress:percent,message});
}

function continuation(ctx, targets, language) {
  if (ctx.dryRun || language == null) return {seen:()=>false, remember(){}, save(){}, clear(){}};
  const scope = JSON.stringify([language,ctx.settings,targets.map(g=>[g.id,[...g.channels]])]);
  const saved = ctx.store.get(RESUME_KEY);
  const matching = saved?.scope === scope;
  const settled = new Set(matching ? list(saved.settled) : []);
  let capped = scope.length > 16000;
  const key = (guide,hash) => `${guide}:${hash}`;
  return {
    seen: (guide,hash) => settled.has(key(guide,hash)),
    remember(guide,hash) {
      if (!/^[a-f0-9]{64}$/.test(hash)) return;
      if (settled.size >= MAX_RESUME_ROWS) capped = true;
      else if (!capped) settled.add(key(guide,hash));
    },
    save() {
      if (settled.size) ctx.store.setMany({[RESUME_KEY]:{scope,settled:[...settled]}},{ttl:3600});
      return capped;
    },
    clear() { if (matching) ctx.store.delete(RESUME_KEY); },
  };
}

function mappings(ctx, selected, hookGuide, started) {
  const playlists = new Set(ctx.playlists.list().map(row => row.id));
  const requested = selected.filter(playlist => playlists.has(playlist));
  const ownersByChannel = new Map();
  for (const playlist of requested) {
    let after = 0;
    for (;;) {
      progress(ctx,started,1,'Reading enabled playlist channels.');
      const channels = ctx.channels.list({playlist_id: playlist, enabled: true, after_id: after, limit: INVENTORY_PAGE});
      if (!channels.length) break;
      for (const row of channels) {
        const mapped = id(row.epg_channel_id);
        if (!mapped) continue;
        if (!ownersByChannel.has(mapped)) ownersByChannel.set(mapped, new Set());
        ownersByChannel.get(mapped).add(playlist);
      }
      after = channels[channels.length - 1].id;
    }
  }
  if (!ownersByChannel.size) return [];
  const guides = [];
  for (const guide of ctx.epgs.list()) {
    let after = 0;
    const mapped = [];
    for (;;) {
      progress(ctx,started,2,'Resolving playlist channels to their guide.');
      const {channels} = ctx.epgs.channels(guide.id, {after_id: after, limit: INVENTORY_PAGE});
      if (!channels.length) break;
      for (const row of channels) {
        const owners = ownersByChannel.get(row.id);
        if (owners && text(row.channel_id)) mapped.push({owners, row});
      }
      after = channels[channels.length - 1].id;
    }
    if (mapped.length) guides.push({id: guide.id, mapped});
  }
  // The host payload contains IDs across playlist kinds without a type. Require an
  // actual mapping to the triggering guide before enriching any sources of a playlist.
  const related = hookGuide ? new Set(guides.find(g => g.id === hookGuide)?.mapped.flatMap(x => [...x.owners]) ?? []) : new Set(requested);
  return guides.map(g => ({id: g.id, channels: new Map(g.mapped.filter(x => [...x.owners].some(p => related.has(p)))
    .map(({row}) => [row.channel_id, [row.name, row.display_name, ...list(row.additional_display_names)].map(text).filter(Boolean)]))}))
    .filter(g => g.channels.size);
}

const norm = v => text(v).normalize('NFKD').toLowerCase().replace(/\p{M}/gu, '').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
const names = (row, kind) => (kind === 'tv' ? [row.name, row.original_name] : [row.title, row.original_title]).map(norm).filter(Boolean);
const yearOf = (row, kind) => Number(text(kind === 'tv' ? row.first_air_date : row.release_date).slice(0, 4)) || null;
const validYear = v => /^(?:19|20)\d{2}$/.test(String(v ?? '')) && Number(v) <= new Date().getUTCFullYear() + 2 ? Number(v) : null;

function evidence(p) {
  const original = text(p.title);
  const yearSuffix = original.match(/\s*(?:\(((?:19|20)\d{2})\)|\s+[-–—]\s+((?:19|20)\d{2}))$/);
  let title = yearSuffix ? original.slice(0, yearSuffix.index).trim() : original;
  const subtitle = text(p.subtitle);
  const desc = text(p.desc);
  const episodeNumbers = list(p.episode_nums);
  const ns = [episodeNumbers.find(n => n?.system === 'xmltv_ns')?.value, p.episode_num].map(text)
    .map(v => v.match(/^(\d+)(?:\/\d+)?\.(\d+)(?:\/\d+)?(?:\.\d*(?:\/\d+)?)?$/)).find(Boolean);
  const plain = [p.episode_num, title, subtitle, desc].map(text).map(v =>
    v.match(/\bS(\d{1,2})\s*\/?\s*E(\d{1,3})\b/i) ?? v.match(/\b(\d{1,2})x(\d{1,3})\b/i) ??
    v.match(/\b(?:Staffel|Season|Temporada|Saison)\s*(\d{1,2})[\s,.–-]+(?:Folge|[ée]pisode|Episodio|Cap[ií]tulo|Teil|Ep\.?)\s*(\d{1,3})\b/i)).find(Boolean);
  const pair = ns ? [Number(ns[1])+1, Number(ns[2])+1] : plain ? [+plain[1],+plain[2]] : null;
  const providerIds = [p.episode_num, ...episodeNumbers.map(n => n?.value)].map(text);
  const episodic = pair || providerIds.some(v => /^(?:EP|SH)\d+/i.test(v)) ||
    EPISODIC_KEYWORDS.some(k => title.toLowerCase().includes(k)) || /\b(?:Folge|Episode|Ep\.|Teil|Part)\s*\d+\s*$/i.test(title);
  if (episodic) title = title.replace(/\s*(?:[-–—]\s*)?(?:\(\d{1,3}\)|\(?S\d{1,2}\s*\/?\s*E\d{1,3}\)?|(?:Folge|Episode|Ep\.|Teil|Part)\s*\d+)\s*$/i, '').trim();
  const split = title.match(/^(.{3,}?)(?:\s+[-–—]\s+|:\s+)(.+)$/);
  const explicitProduction = desc.match(/(?:\b(?:Produced in|Production year|Produktionsjahr|Herstellungsjahr)\s*:?\s*|^(?:USA|UK|US|GB|DE|FR|IT|ES|CA|AU|Deutschland|Frankreich|Großbritannien)(?:\s*\/\s*[A-Z]{2,3})*\s+|^(?:Spielfilm|Film|Thriller|Drama|Komödie|Dokumentation)\s+)((?:19|20)\d{2})\b/iu)?.[1];
  return {title, subtitle, desc, episodic: Boolean(episodic), pair, possibleFilm: Boolean(subtitle && providerIds.some(v=>/^(?:MV|SP)\d+/i.test(v))),
    year: episodic ? null : validYear(p.production_year) ?? validYear(yearSuffix?.[1] ?? yearSuffix?.[2]) ?? validYear(explicitProduction),
    base: split?.[1], suffix: split?.[2]};
}

function tmdbReader(ctx, cached, info, started) {
  const language = text(ctx.settings.tmdb_language).replace('_','-') || text(info.language);
  const current = new Map();
  let calls = 0;
  function get(path, query = {}, validate = () => true) {
    if (language) query = {language, ...query};
    const key = JSON.stringify([path,query]);
    if (current.has(key)) return current.get(key);
    const known = cached.get(key);
    if (known === null || (known !== undefined && validate(known))) return known;
    if (calls >= MAX_LOOKUPS || Date.now() - started > RUN_MS) {
      throw new BudgetReached('Lookup budget reached. Completed batches are retained; rerun to continue.');
    }
    ctx.heartbeat({message:'Looking up programme metadata in TMDB.'});
    calls++;
    let response;
    try { response = ctx.tmdb.get(path, query); }
    catch { throw new Stopped('TMDB could not be reached. Retry the run when the integration is available.'); }
    if (!response.ok && response.status === 404 && !path.startsWith('/search/')) {
      cached.put(key, null, DAY);
      return null;
    }
    const data = response.data;
    const detailId = path.match(/^\/(?:tv|movie)\/(\d+)$/)?.[1];
    if (!response.ok || !data || typeof data !== 'object' || Array.isArray(data) ||
        (path.startsWith('/search/') && (!Array.isArray(data.results) || !Number.isInteger(data.total_pages) || data.total_pages < 0)) ||
        (detailId && data.id !== Number(detailId))) {
      throw new Stopped('TMDB lookup failed. Check Settings > Integrations and retry; no failed lookup is cached.');
    }
    if (!validate(data)) return undefined; // Malformed identity evidence is not absence or cacheable.
    if (JSON.stringify(data).length <= 256000) {
      current.set(key,data);
      if (current.size > 24) current.delete(current.keys().next().value);
    }
    cached.put(key,data,7 * DAY);
    return data;
  }
  return {get, language, lookups:()=>calls};
}

function candidateRows(tmdb, kind, query, year) {
  const params = {query, include_adult: false, ...(year ? {[kind === 'movie' ? 'year' : 'first_air_date_year']:year} : {})};
  const response = tmdb.get(`/search/${kind}`, params);
  if (!Array.isArray(response?.results)) throw new Stopped('TMDB returned an invalid search result; retry the run.');
  const pages = response.total_pages ?? 1;
  const byId = new Map(response.results.filter(r => id(r?.id)).map(r => [r.id, {kind, row:r}]));
  // Do not infer uniqueness from an incomplete search cohort.
  if (pages > 3) return null;
  for (let page = 2; page <= pages; page++) {
    const extra = tmdb.get(`/search/${kind}`, {...params, page});
    if (!Array.isArray(extra?.results)) throw new Stopped('TMDB returned an invalid search page; retry the run.');
    for (const r of extra.results) if (id(r?.id) && !byId.has(r.id)) byId.set(r.id,{kind,row:r});
  }
  return [...byId.values()].filter(c => !year || yearOf(c.row,kind) === year);
}

function exact(a, b) { return Boolean(norm(a) && norm(a) === norm(b)); }
function aliases(tmdb, c, title) {
  const path = `/${c.kind}/${c.row.id}`;
  const region = tmdb.language.match(/^[a-z]{2}-([a-z]{2})$/i)?.[1]?.toUpperCase();
  const validList = (items, valid) => Array.isArray(items) && items.every(valid);
  if (region) {
    const data = tmdb.get(`${path}/alternative_titles`, {}, d => validList(d.titles ?? d.results,
      r => text(r?.iso_3166_1) && text(r?.title)));
    if (data === undefined) return undefined;
    if (list(data?.titles ?? data?.results).some(r => r.iso_3166_1 === region && exact(r.title,title))) return true;
  }
  const lang = tmdb.language.split('-')[0].toLowerCase();
  if (!lang) return undefined;
  const data = tmdb.get(`${path}/translations`, {}, d => validList(d.translations,
    r => text(r?.iso_639_1) && r.data && typeof r.data === 'object' && !Array.isArray(r.data)));
  return data === undefined ? undefined : list(data?.translations).some(r =>
    r.iso_639_1 === lang && exact(r.data.title ?? r.data.name,title));
}

function titleCohort(tmdb, rows, title, allowAliasOnly) {
  const key = norm(title);
  const matches = rows.filter(c=>names(c.row,c.kind).includes(key));
  const rivals = rows.filter(c=>!names(c.row,c.kind).includes(key));
  if (!matches.length && !allowAliasOnly) return [];
  // Never pick a direct hit while leaving plausibly equal search rivals unexamined.
  if (matches.length > 6 || rivals.length > 4) return null;
  for (const c of rivals) {
    const alias = aliases(tmdb,c,title);
    if (alias === undefined) return null;
    if (alias) matches.push({...c,alias:true});
  }
  return matches;
}

function explicitIds(p) {
  const refs = [];
  for (const url of list(p.urls)) {
    const tmdb = text(url?.value).match(/^https?:\/\/(?:www\.)?themoviedb\.org\/(movie|tv)\/([1-9]\d*)(?:[-/?#]|$)/i);
    const imdb = text(url?.value).match(/^https?:\/\/(?:www\.)?imdb\.com\/title\/(tt\d+)(?:[/?#]|$)/i);
    if (tmdb && id(tmdb[2])) refs.push({kind:tmdb[1].toLowerCase(), id:Number(tmdb[2])});
    else if (imdb) refs.push({imdb:imdb[1].toLowerCase()});
  }
  return [...new Map(refs.map(ref => [JSON.stringify(ref),ref])).values()];
}

function episodeFor(tmdb, c, pair) {
  if (c.kind !== 'tv' || !pair || !Number.isSafeInteger(pair[0]) || !id(pair[1])) return undefined;
  const [season, episode] = pair;
  return tmdb.get(`/tv/${c.row.id}/season/${season}/episode/${episode}`, {append_to_response:'images', include_image_language:'null'},
    e => e.season_number === season && e.episode_number === episode && Boolean(norm(e.name)));
}

function similarity(a, b) {
  const A = new Set(norm(a).split(' ').filter(w=>w.length >= 4));
  const B = new Set(norm(b).split(' ').filter(w=>w.length >= 4));
  const common = [...A].filter(w=>B.has(w)).length;
  return common >= 5 ? (2*common)/(A.size+B.size) : 0;
}

const LANGUAGE_MARKERS = {
  de:'ä|ö|ü|ß| der | die | das | und | ist | nicht | eine | einen | nach | wird ',
  en:' the | and | is | of | to | with | from | that | this | when | which ',
  es:'ñ|¿|¡| el | la | los | las | que | una | por | con | para | del | está ',
  fr:" le | la | les | une | des | que | qui | avec | pour | dans | est | c'est ",
  it:' il | la | che | una | con | per | del | degli | nella | sono ',
  pt:'ã| o | a | os | as | que | uma | com | para | está | não ',
};
function localized(overview, language) {
  const iso = language.split('-')[0].toLowerCase();
  if (overview.length < 30 || !Object.hasOwn(LANGUAGE_MARKERS,iso)) return true;
  const sentence = ` ${overview.toLowerCase()} `;
  const hits = terms => terms.split('|').filter(term=>sentence.includes(term)).length;
  const need = Math.max(3,hits(LANGUAGE_MARKERS[iso])+2);
  return !Object.entries(LANGUAGE_MARKERS).some(([key,terms])=>key!==iso && hits(terms)>=need);
}

function select(tmdb, p, e, channels) {
  const resolved = (c, data) => {
    const year = c.kind === 'tv' && e.possibleFilm ? null : e.year;
    return data?.id === c.row.id && (!year || yearOf(data,c.kind) === year) ? {kind:c.kind,data,episode:c.episode} : null;
  };
  const explicit = explicitIds(p);
  if (explicit.length) {
    // All supported identifiers must resolve to the same work, not simply the first URL.
    let chosen;
    for (const ref of explicit) {
      let rows;
      if (ref.imdb) {
        const found = tmdb.get(`/find/${ref.imdb}`, {external_source:'imdb_id'});
        rows = ['movie','tv'].flatMap(kind=>list(found?.[`${kind}_results`]).filter(row=>id(row?.id)).map(row=>({kind,row})));
      } else rows = [{kind:ref.kind,row:{id:ref.id}}];
      if (rows.length !== 1 || (e.episodic && rows[0].kind !== 'tv')) return null;
      const c = rows[0];
      if (chosen && (chosen.kind !== c.kind || chosen.row.id !== c.row.id)) return null;
      chosen = c;
    }
    const episode = episodeFor(tmdb,chosen,e.pair);
    chosen.episode = episode && (!e.subtitle || exact(episode.name,e.subtitle)) ? episode : null;
    const details = tmdb.get(`/${chosen.kind}/${chosen.row.id}`);
    const match = resolved(chosen,details);
    return match && {...match,explicit:true};
  }
  const title = norm(e.title);
  if (!title || e.title.length > 255) return null;
  const types = e.episodic || e.possibleFilm ? ['tv'] : ['movie','tv'];
  const cohorts = types.map(kind => candidateRows(tmdb,kind,e.title,e.possibleFilm ? null : e.year));
  if (cohorts.some(c=>c === null)) return null;
  const all = cohorts.flat();
  if (!all.length && e.possibleFilm && !e.episodic) {
    if (e.base) {
      const base = candidateRows(tmdb,'tv',e.base,null);
      if (base === null || base.length) return null;
    }
    const full = `${e.title} - ${e.subtitle}`;
    if (full.length > 255) return null;
    const rows = candidateRows(tmdb,'movie',full,e.year);
    const movies = rows && titleCohort(tmdb,rows,full,false);
    if (movies?.length !== 1 || movies[0].alias) return null;
    const movie = tmdb.get(`/movie/${movies[0].row.id}`);
    if (!movie || !names(movie,'movie').includes(norm(full)) || (!e.year && similarity(e.desc,movie.overview) < .65)) return null;
    return resolved(movies[0],movie);
  }
  let eligible = titleCohort(tmdb,all,e.title,Boolean(e.year || e.pair || e.desc.length >= 40));
  if (eligible === null) return null;
  let matchedTitle = title;
  let shortened = false;
  let expectedEpisodeTitle = e.subtitle;
  if (!eligible.length && e.base && e.pair && e.suffix && (!e.subtitle || exact(e.subtitle,e.suffix))) {
    // A shortened compound title can only win with verified episode evidence.
    matchedTitle = norm(e.base);
    shortened = true;
    const base = candidateRows(tmdb,'tv',e.base,null);
    if (base === null) return null;
    eligible = titleCohort(tmdb,base,e.base,false);
    if (eligible === null) return null;
    expectedEpisodeTitle = e.subtitle || e.suffix;
  }
  if (!eligible.length || eligible.length > 6) return null;
  if (e.pair) {
    for (const c of eligible) {
      const episode = episodeFor(tmdb,c,e.pair);
      if (episode === undefined && eligible.length > 1) return null;
      c.episode = episode && (!expectedEpisodeTitle || exact(episode.name,expectedEpisodeTitle)) ? episode : null;
    }
    // Work and episode identity are distinct. Discard wrong episode metadata even
    // when an independently unique full series title can still supply series art.
    if (shortened || eligible.length > 1) eligible = eligible.filter(c=>c.episode);
    if (!eligible.length) return null;
  }
  const hydrate = c => {
    const detail = tmdb.get(`/${c.kind}/${c.row.id}`, eligible.length > 1 ? {append_to_response:'credits'} : {});
    if (!resolved(c,detail) || (!c.alias && !names(detail,c.kind).includes(matchedTitle))) return null;
    return detail;
  };
  if (eligible.length === 1) return resolved(eligible[0],hydrate(eligible[0]));
  const details = eligible.map(c=>hydrate(c));
  if (details.some(d=>!d)) return null;
  const cn = new Set(channels.map(ch => norm(ch).replace(/(?: (?:hd|fhd|uhd|4k|8k))+$/,'')));
  const desc = ` ${norm(e.desc)} `;
  const hits = details.map((d,i)=>{
    const credits = [...list(d.credits?.cast).slice(0,8), ...list(d.credits?.crew).filter(r=>r?.job === 'Director')];
    const people = new Set(credits.map(x=>norm(x?.name)).filter(n=>n.includes(' ') && desc.includes(` ${n} `)));
    const network = list(d.networks).some(n=>cn.has(norm(n?.name)) && norm(n?.name));
    const synopsis = similarity(e.desc,eligible[i].episode?.overview || d.overview);
    return {i, synopsis, people:people.size, network};
  });
  const leads = hits.filter(h=>h.synopsis >= .65 || h.people >= 2 || (h.network && h.synopsis >= .35));
  if (leads.length !== 1 || hits.some(h=>h.i !== leads[0].i && h.synopsis >= .35)) return null;
  const best = leads[0].i;
  return resolved(eligible[best],details[best]);
}

function geometry(i, role) {
  let w = i?.width, h = i?.height;
  const ratio = i?.aspect_ratio;
  if (!(w > 0 && h > 0) && ratio > 0 && ratio < 10) {
    w = role === 'poster' ? 500 : 1280;
    h = Math.round(w / ratio);
  }
  if (!id(w) || !id(h) || w > 10000 || h > 10000 || (ratio > 0 && Math.abs(w/h-ratio) > .02)) return null;
  return (role === 'poster' ? Number(w) < Number(h) : Number(w) > Number(h)) ? [Number(w),Number(h)] : null;
}
const http = v => typeof v === 'string' && v.length <= 10000 && /^https?:\/\/[^\s/?#]+(?:[/?#][^\s]*)?$/i.test(v);
function roleOf(image) {
  const role = text(image?.type).toLowerCase();
  return role === 'screenshot' ? 'still' : role;
}
function hasRole(images, role) {
  return images.some(i => {
    if (!http(i?.url)) return false;
    const sized = i.width > 0 && i.height > 0;
    const orient = sized ? (i.width > i.height ? 'L' : i.width < i.height ? 'P' : '') : text(i.orient).toUpperCase();
    const kind = roleOf(i);
    if (role === 'poster') return ((kind === 'poster' || !kind) && orient === 'P') || (kind === 'poster' && !sized && !orient);
    return kind === role && (orient === 'L' || (!sized && !orient));
  });
}
const imagePath = v => /^\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(text(v));
const imageDto = (path, role, width, height) => ({
  url:`https://image.tmdb.org/t/p/${role==='poster'?'w500':role==='still'?'w780':'w1280'}${path}`,
  type:role,width,height,orient:role==='poster'?'P':'L',size:1
});
function pickImages(items, role, language, detailPath, max) {
  const lang = language.split('-')[0].toLowerCase();
  const preference = role === 'poster' ? [lang,null,'en'] : [lang,'en',null];
  const rank = i => { const at = preference.indexOf(i.iso_639_1 || null); return at < 0 ? preference.length : at; };
  const candidates = list(items).filter(i=>imagePath(i?.file_path) && geometry(i,role));
  candidates.sort((a,b)=>rank(a)-rank(b) || (role !== 'poster' ? Math.abs(a.width/a.height-16/9)-Math.abs(b.width/b.height-16/9) || 0 : 0) ||
    Number(b.file_path===detailPath)-Number(a.file_path===detailPath) || (Number(b.vote_average)||0)-(Number(a.vote_average)||0) ||
    (Number(b.vote_count)||0)-(Number(a.vote_count)||0) || (a.file_path < b.file_path ? -1 : a.file_path > b.file_path ? 1 : 0));
  const unique = new Set();
  return candidates.filter(i=>!unique.has(i.file_path) && unique.add(i.file_path)).slice(0,max).map(i=>imageDto(text(i.file_path),role,...geometry(i,role)));
}

function programmeChanges(p, ctx, tmdb, channelNames) {
  const s = ctx.settings;
  const textOverwrite = flag(s,'overwrite_existing',false);
  const imageOverwrite = textOverwrite || flag(s,'replace_existing_artwork',false);
  const mapper = flag(s,'map_genres_to_kodi_guide_genres',false) ? 'kodi' : flag(s,'map_genres_to_epg_categories',flag(s,'map_emby_genres',false)) ? 'emby' : '';
  const wantsCategory = flag(s,'enrich_categories') && (textOverwrite || !text(p.category));
  const wantsDesc = flag(s,'enrich_descriptions') && (textOverwrite || !text(p.desc));
  const old = list(p.images);
  const sourcePrimary = Boolean(text(p.icon));
  // Alpha.11 selects Wide across roles, ahead of the stored icon. Even a new
  // still or a missing secondary backdrop could displace visible provider art.
  const sourceWide = old.some(i=>text(i?.url) && Number(i.height) > 0 && Number(i.width) > Number(i.height));
  const canAddWide = imageOverwrite || (!sourcePrimary && !sourceWide);
  const poster = flag(s,'enrich_posters') && (imageOverwrite || (!sourcePrimary && !hasRole(old,'poster')));
  const backdrop = flag(s,'enrich_backdrops') && canAddWide && (imageOverwrite || !hasRole(old,'backdrop'));
  const episode = flag(s,'enrich_episode_details');
  const e = evidence(p);
  if (!e.title) return {};
  const changes = {};
  const detected = mapper && flag(s,'keyword_category_detection') ? detectCategory(p.title) : '';
  const keyword = wantsCategory ? detected : '';
  const setText = (k,v) => { if (text(v) && v !== p[k] && v.length <= 10000) changes[k]=v; };
  if (keyword) setText('category', mapGenres([keyword],null,mapper));
  if (wantsCategory && mapper && text(p.category) && !keyword) setText('category', mapGenres(p.category.split(','),null,mapper));
  const wantsStill = episode && e.pair && flag(s,'enrich_backdrops') && canAddWide && (imageOverwrite || !hasRole(old,'still'));
  if (!tmdb || (!poster && !backdrop && !wantsStill && !wantsDesc && (!wantsCategory || keyword))) return changes;
  const sensitiveKeyword = ['Sports','News'].includes(detected);
  // Without an independent clue there is no reason to spend lookups on a live label.
  if (sensitiveKeyword && !explicitIds(p).length && (!e.desc || (!poster && !backdrop && !wantsStill))) return changes;
  const match = select(tmdb,p,e,channelNames);
  if (!match) {
    if (!keyword && wantsCategory && mapper && e.episodic) setText('category','Series');
    return changes;
  }
  if (sensitiveKeyword && !match.explicit && similarity(e.desc,match.episode?.overview || match.data.overview) < .65) return changes;
  const {kind,data,episode: ep} = match;
  if (wantsCategory && !keyword) {
    const genres = list(data.genres).map(g=>text(g?.name)).filter(Boolean);
    setText('category',mapGenres(genres,kind,mapper));
  }
  if (wantsDesc) {
    const episodeOverview = episode ? text(ep?.overview) : '';
    setText('desc', episodeOverview && localized(episodeOverview,tmdb.language) ? episodeOverview : text(data.overview));
  }
  const fresh = [];
  if (poster || backdrop) {
    const languages = [...new Set([tmdb.language.split('-')[0] || 'en','en','null'])].join(',');
    const path = `/${kind}/${data.id}/images`;
    // Explicit null suppresses the host's automatic language query parameter.
    const imgs = tmdb.get(path, {language:null, include_image_language:languages});
    if (poster) {
      const preferred = pickImages(imgs?.posters,'poster',tmdb.language,data.poster_path,1);
      fresh.push(...(preferred.length ? preferred : pickImages(tmdb.get(path,{language:null})?.posters,'poster',tmdb.language,data.poster_path,1)));
    }
    if (backdrop) {
      fresh.push(...pickImages(imgs?.backdrops,'backdrop',tmdb.language,data.backdrop_path,2));
      if (!list(imgs?.backdrops).length && !old.some(i=>roleOf(i)==='backdrop') && imagePath(data.backdrop_path)) {
        // A declared backdrop is a fill-only fallback. Don't invent its dimensions or promote it to primary.
        fresh.push(imageDto(text(data.backdrop_path),'backdrop',0,0));
      }
    }
  }
  if (wantsStill && ep) {
    const stills = pickImages(ep.images?.stills,'still',tmdb.language,ep.still_path,1);
    if (!list(ep.images?.stills).length && !old.some(i=>roleOf(i)==='still') && imagePath(ep.still_path)) {
      stills.push(imageDto(text(ep.still_path),'still',0,0));
    }
    fresh.push(...stills);
  }
  if (!fresh.length) return changes;
  const replacedRoles = new Set(fresh.map(i=>i.type));
  const kept = old.filter(i=>!imageOverwrite || !replacedRoles.has(roleOf(i)));
  if (!kept.every(i=>http(i?.url))) return changes; // The host replaces the whole list; don't drop bad source entries implicitly.
  const images = [...kept,...fresh.filter(i=>!kept.some(k=>k.url===i.url && roleOf(k)===i.type))];
  if (images.length > 100) return changes;
  if (JSON.stringify(images) !== JSON.stringify(old)) changes.images = images;
  const primary = old.find(i=>i?.url === p.icon);
  const newPrimary = !text(p.icon) ? fresh.find(i=>i.type==='poster') : imageOverwrite && primary && fresh.find(i=>i.type===roleOf(primary));
  if (newPrimary) setText('icon',newPrimary.url);
  return changes;
}

function comparableProgramme(programme) {
  // Host JSON may reorder fields, including keys within image objects.
  return JSON.stringify(programme, (_, value) => value && typeof value === 'object' && !Array.isArray(value)
    ? Object.fromEntries(Object.keys(value).sort().map(key=>[key,value[key]])) : value);
}

function readGuide(ctx, guide, tmdb, cached, resume, counts, started) {
  // Always restart at the beginning on a stale hash. Row IDs are not generation IDs.
  // Only settled rows with exact, freshly read hashes can skip lookups.
  const channel_ids = [...guide.channels.keys()];
  for (let attempt=0; attempt<3; attempt++) {
    let after = 0, processed = 0;
    for (;;) {
      progress(ctx,started,null,`Checking mapped programmes (${counts.programmes_updated} updated).`);
      const page = ctx.epgs.programmes(guide.id, {after_id:after, limit:PAGE, channel_ids});
      if (page.status !== 'ok') return page.status;
      // Commit smaller groups: an interruption loses at most one group of pending patches.
      const rows = page.programmes;
      let stale = false;
      for (let offset=0; offset<rows.length; offset+=10) {
        const group = rows.slice(offset,offset+10), patches = [], expected = new Map();
        let stopped;
        for (const {id,hash,programme:p} of group) {
          if (!guide.channels.has(p.channel) || resume.seen(guide.id,hash)) continue;
          const before = tmdb?.lookups();
          let changes;
          try { changes = programmeChanges(p,ctx,tmdb,guide.channels.get(p.channel)); }
          catch (e) {
            if (!(e instanceof BudgetReached)) throw e;
            stopped = e;
            break;
          }
          const lookedUp = tmdb?.lookups() !== before;
          if (Object.keys(changes).length) {
            patches.push({id,hash,changes});
            if (lookedUp && !ctx.dryRun) expected.set(id,comparableProgramme({...p,...changes}));
          } else if (lookedUp) resume.remember(guide.id,hash);
        }
        if (patches.length) {
          ctx.heartbeat({message:'Validating and applying programme changes.'});
          const update = ctx.epgs.updateProgrammes(guide.id,patches);
          if (update.status === 'stale') { stale = true; break; }
          if (!['applied','noop'].includes(update.status)) return update.status;
          counts.programmes_updated += update.updated;
          if (ctx.dryRun && update.status === 'applied') counts.programmes_would_update += patches.length;
          if (expected.size) {
            // A successful CAS doesn't return the new hashes. Reread only this group
            // and don't bless a concurrent edit or rebuild as settled.
            const fresh = ctx.epgs.programmes(guide.id,{after_id:group[0].id-1,limit:group.length,channel_ids});
            if (fresh.status === 'ok') for (const {id,hash,programme} of fresh.programmes) {
              if (expected.has(id) && expected.get(id) === comparableProgramme(programme)) resume.remember(guide.id,hash);
            }
          }
        }
        if (stopped) throw stopped;
        processed += group.length;
      }
      cached.save();
      if (stale) break;
      if (page.next == null) { counts.programmes_processed += processed; return 'ok'; }
      if (!rows.length || page.next <= after) return 'unavailable';
      after = page.next;
    }
  }
  return 'stale';
}

function enrich(ctx, playlists, hookGuide) {
  return lockRun(ctx, () => {
    const started = Date.now();
    const targets = mappings(ctx,playlists,hookGuide,started);
    if (!targets.length) return hookGuide ? ctx.success('No related, owned enabled playlist mappings.') : ctx.failure('Playlist is not owned or has no enabled EPG mappings.');
    const useTmdb = flag(ctx.settings,'enrich_from_tmdb');
    const info = useTmdb ? ctx.tmdb.info() : {};
    const cached = cache(ctx);
    const tmdb = info.configured ? tmdbReader(ctx,cached,info,started) : null;
    const resume = continuation(ctx,targets,tmdb?.language);
    const data = {programmes_processed:0,programmes_updated:0,programmes_would_update:0,guides:[]};
    try {
      for (const guide of targets) data.guides.push({id:guide.id,status:readGuide(ctx,guide,tmdb,cached,resume,data,started)});
    } catch (e) {
      if (e instanceof Stopped) {
        cached.save();
        const capped = e instanceof BudgetReached && resume.save();
        return ctx.failure(capped ? 'Run budget and continuation limit reached. Retry with a narrower playlist scope.' : e.message,data);
      }
      throw e;
    }
    if (data.guides.some(g=>g.status !== 'ok')) return ctx.failure('Some guide caches were unavailable, busy, or changed during enrichment. Retry after the rebuild finishes.',data);
    if (useTmdb && !tmdb) return ctx.failure('TMDB is not configured in Settings > Integrations. Only local category detection was available.',data);
    ctx.heartbeat(100,'EPG enrichment finished.');
    resume.clear();
    return ctx.success(ctx.dryRun ? `${data.programmes_would_update} programmes would be updated.` : `${data.programmes_updated} programmes updated.`,data);
  });
}

export function runAction(action, input, ctx) {
  if (action === 'enrich_epg') {
    const playlist = id(input?.playlist_id);
    return playlist ? enrich(ctx,[playlist],null) : ctx.failure('Playlist is required.');
  }
  if (action === 'clear_state') return lockRun(ctx,()=>{
    ctx.heartbeat({message:'Clearing the current user’s enrichment cache.'});
    if (!ctx.dryRun) ctx.store.delete([...CACHE_KEYS,RESUME_KEY]);
    return ctx.success(ctx.dryRun ? 'Would clear the current user’s enrichment cache.' : 'Enrichment cache cleared. Guide programmes were not changed.');
  });
  if (action === 'health_check') {
    if (!id(ctx.user?.id)) return ctx.failure('An execution user is required.');
    try {
      const info = ctx.tmdb.info();
      return ctx.success('EPG Enricher is available.',{plugin_id:'epg-enricher',tmdb_configured:info.configured === true,
        tmdb_cache_entries:cache(ctx).count(),timestamp:new Date().toISOString(),preserved_primary_endpoint:false});
    } catch { return ctx.failure('The editor could not read TMDB configuration or plugin cache.'); }
  }
  return ctx.failure('Unsupported action.');
}

export function runHook(hook, input, ctx) {
  if (hook !== 'epg.cache.generated' || !flag(ctx.settings,'auto_run_on_cache')) return ctx.success('Hook ignored.');
  const guide = id(input?.epg_id), owner = id(input?.user_id);
  if (!guide || !owner || owner !== id(ctx.user?.id)) return ctx.failure('Invalid guide or execution user in hook payload.');
  const selected = ids(input.playlist_ids);
  const setting = ctx.settings.auto_run_playlists;
  const configured = ids(setting);
  const restricted = setting != null && (!Array.isArray(setting) || setting.length > 0) && setting !== '';
  const playlists = restricted ? selected.filter(p=>configured.includes(p)) : selected;
  return playlists.length ? enrich(ctx,playlists,guide) : ctx.success('No matching playlists for auto-run.');
}

// Genre and title classifications use the same vocabulary and precedence as PHP.
const EPISODIC_KEYWORDS = ['soko ', 'tatort', 'polizeiruf', 'watzmann ermittelt', 'in aller freundschaft', 'sturm der liebe', 'großstadtrevier', 'grossstadtrevier', 'rote rosen', 'gute zeiten schlechte zeiten', 'gzsz'];
const COMPACT = {
  News:'news|nachrichten|journalism|journalismus|current affairs|tagesschau|heute|wetter|politik|politics|magazin|business|wirtschaft|finance',
  Sports:'sport|sports|basketball|baseball|football|tennis|golf|cycling|radsport|boxing|boxen|mma|ufc|darts|snooker|billard|eishockey|hockey|handball|volleyball|ski|biathlon|wintersport|leichtathletik|athletics|olympia|olympics|esports|e-sport',
  Kids:'kids|kinder|children|childrens|disney|cartoon|animated kids|preschool|vorschule|jugend|youth|nickelodeon|kika',
  Movie:'action|adventure|abenteuer|horror|thriller|science fiction|fantasy|romance|liebesfilm|war|kriegsfilm|tv movie|tv-film|spielfilm|film|movie|romantik|romanze|erotik|erotic|martial arts|kampfsport-film|historical drama|historiendrama|biopic|biografie|biography|musical|comedy|komödie|crime|krimi|mystery|drama|western|animation|family|familie',
  Series:'action & adventure|action & abenteuer|sci-fi & fantasy|war & politics|krieg & politik|soap|reality|talk|serie|series|tv-serie|tv serie|sitcom|sketch|telenovela|soap opera|mini-series|miniserie|limited series|anime|game show|gameshow|spielshow|quiz|quizshow|cooking show|kochshow|lifestyle|reality-tv|doku-soap',
  Documentary:'documentary|dokumentarfilm|dokumentation|history|historie|doku|docu|reportage|report|natur|nature|tier|tiere|animals|wildlife|wissenschaft|science|technik|technology|reise|travel|true crime|crime documentary|history channel|geschichte',
  Music:'music|musik|konzert|concert|musikvideo|music video|oper|opera|klassik|classical',
  Education:'education|bildung|lehrfilm|tutorial|sprachkurs|language|wissensmagazin',
};
const KEYWORDS = {
  Sports:"formel 1|formula 1|f1|motogp|nascar|dtm|formel e|formula e|indycar|rallye|rally|bundesliga|champions league|europa league|conference league|premier league|la liga|serie a|ligue 1|eredivisie|dfb-pokal|dfb pokal|copa america|euro 2024|em 2024|world cup|weltmeisterschaft|copa del rey|fifa|uefa|fußball|fussball|soccer|nfl|nba|nhl|mlb|mls|super bowl|wimbledon|roland garros|us open tennis|australian open|atp|wta|biathlon|ski alpin|skispringen|ski jumping|langlauf|cross-country skiing|bob|rodeln|luge|tour de france|giro d'italia|vuelta|boxen|boxing|ufc|mma|olympia|olympics|olympische spiele|leichtathletik|athletics|handball|volleyball|eishockey|ice hockey|golf|rugby|cricket|darts|snooker|sportschau|sport1|ringen|wrestling|schwimmen|swimming|sport-clips|sky sport|dazn|eurosport|reitsport|pferderennen|pferdesport|segeln|rudern|kanu|turnen|gymnastik|fechten|judo|karate|taekwondo",
  News:'tagesschau|tagesthemen|heute|heute journal|rtl aktuell|sat.1 nachrichten|newstime|cnn|bbc news|sky news|euronews|al jazeera|ntv|n-tv|welt news|ard extra|zdf spezial|nachrichten|news|breaking news|morgenmagazin|moma|frühstücksfernsehen|presseclub|anne will|hart aber fair|markus lanz|maischberger|sandra maischberger|wetter|weather|zib|punkt 12|mittagsmagazin|logo!|maybrit illner',
  Kids:'kika|kinder|kids|junior|nick|nickelodeon|nicktoons|cartoon network|disney channel|disney junior|super rtl|toggo|sesamstraße|sesame street|peppa pig|peppa wutz|paw patrol|spongebob|bluey|bob der baumeister|bob the builder|feuerwehrmann sam|fireman sam|bibi blocksberg|bibi und tina|benjamin blümchen|die sendung mit der maus|löwenzahn|wickie|sandmann|sendung mit der maus|maus|pixi|heidi',
  Documentary:'terra x|planet erde|planet earth|national geographic|nat geo|discovery|arte doku|zdf doku|ard doku|dokumentation|documentary|doku|history channel|history|galileo|abenteuer leben|wissen|quarks|nano|scobel|leschs kosmos|woher wissen wir das|37 grad|reportage|planet wissen|welt der wunder|auf entdeckungsreise|expeditionen|mission erde|zdfinfo doku',
};
const KODI = 'Sport|Sports Event|Sports Talk|Archery|Rodeo|Card Games|Martial Arts|Basketball|Baseball|Hockey|Football|Boxing|Golf|Auto Racing|Playoff Sports|Hunting|Gymnastics|Shooting|Sports non-event|News|Public Affairs|Newsmagazine|Entertainment|Community|Talk|Interview|Weather|Comedy|Comedy-Drama|Romance-Comedy|Sitcom|Comedy-Romance|Musical|Music|Musical Comedy|Documentary|History|Biography|Educational|Animals|Nature|Health|Animation|Animated|Anime|Children|Cartoon|Family|Movie|Drama|Romance|Historical Drama|Outdoors|Special|Reality|Suspense|Horror|Horror Suspense|Paranormal|Thriller|Fantasy|Action|Adventure|Action and Adventure|Crime|Crime Drama|Mystery|Science Fiction|Series|Western|Soap|Variety|War|Law|Adults Only|Auto|Collectibles|Travel|Shopping|House Garden|Home and Garden|Gardening|Fitness Health|Fitness|Home Improvement|How-To|Cooking|Fashion|Aviation|Dance|Auction|Art|Exercise|Parenting|Consumer|Game Show|Other|Unknown|Religious|Anthology'.split('|');
const kodiLabels = new Map(KODI.map(label=>[norm(label),label]));
for (const [k,v] of Object.entries({sports:'Sport',motorsport:'Auto Racing',politics:'Public Affairs',education:'Educational',kids:'Children',film:'Movie','action adventure':'Action and Adventure','sci fi':'Science Fiction',gameshow:'Game Show'})) kodiLabels.set(k,v);
const kodiCombos = [['comedy','drama','Comedy-Drama'],['romance','comedy','Romance-Comedy'],['horror','suspense','Horror Suspense'],['action','adventure','Action and Adventure'],['crime','drama','Crime Drama'],['fitness','health','Fitness Health'],['home','garden','Home and Garden']];
const compact = new Map(Object.entries(COMPACT).flatMap(([label, terms])=>terms.split('|').map(t=>[t,label])));
const detectors = Object.entries(KEYWORDS).map(([label,terms])=>[label,new RegExp(`(?:^|[\\s\\-/|:.,;!?(\\[])(?:${terms.split('|').map(t=>t.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('|')})(?:$|[\\s\\-/|:.,;!?)\\]])`,'iu')]);
function detectCategory(title) { return detectors.find(([,pattern])=>pattern.test(title))?.[0] ?? ''; }
function mapGenres(raw,type,mapper) {
  const genres = raw.map(text).filter(Boolean), lower = genres.map(g=>g.toLowerCase());
  if (mapper === 'kodi') return kodiCombos.find(([a,b])=>lower.includes(a)&&lower.includes(b))?.[2] ?? lower.map(norm).map(k=>kodiLabels.get(k)).find(Boolean) ?? genres[0] ?? '';
  if (mapper !== 'emby') return genres[0] ?? '';
  const labels = new Set(lower.map(k=>compact.get(k)));
  if (labels.has('Sports')) return 'Sports';
  if (labels.has('Kids') || type==='tv' && ['animation','family','familie'].some(k=>lower.includes(k))) return 'Kids';
  if (labels.has('News') && type!=='tv') return 'News';
  if (labels.has('Documentary')) return 'Documentary';
  if (type) return type==='tv'?'Series':'Movie';
  return ['Movie','Series','Music','Education','News'].find(k=>labels.has(k)) ?? genres[0] ?? '';
}
