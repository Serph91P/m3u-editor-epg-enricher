import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { createHash } from 'node:crypto';

const prelude = fs.readFileSync(`${process.env.ALPHA11_HOST ?? '../m3u-editor'}/src/plugins/prelude.js`, 'utf8');
const root = process.env.JS21_RUNTIME ?? new URL('../rust/', import.meta.url).pathname;
const work = (title, extra = {}) => ({title, channel: 'one', icon: '', images: [], category: '', desc: '', ...extra});
const movie = (id, title, year = 2020, extra = {}) => ({id, title, release_date: `${year}-01-01`, ...extra});
const tv = (id, name, extra = {}) => ({id, name, first_air_date: '2010-03-01', ...extra});
const poster = {file_path: '/poster.jpg', width: 600, height: 900, iso_639_1: 'en'};
const backdrop = {file_path: '/backdrop.jpg', width: 1280, height: 720, iso_639_1: null};

async function scenario(initial, options = {}) {
  const manifest = JSON.parse(fs.readFileSync(`${root}/plugin.json`, 'utf8'));
  const script = fs.readFileSync(`${root}/plugin.js`, 'utf8');
  const guides = new Map(initial.map((rows, i) => [i + 1, rows]));
  const mappings = options.mappings ?? [[{id: 11, channel_id: 'one'}, {id: 12, channel_id: 'other'}], [{id: 21, channel_id: 'second'}]];
  const playlists = options.playlists ?? [[{id: 1, epg_channel_id: 11, enabled: true}, {id: 2, epg_channel_id: 21, enabled: true}, {id: 3, epg_channel_id: 12, enabled: false}]];
  const state = new Map(), locks = new Map(), calls = [];
  const hash = p => createHash('sha256').update(JSON.stringify(p)).digest('hex');
  let sequence = 0;
  let intercept = options.beforeUpdate;
  function run(action, input = {playlist_id: 1}, settings = {}, dryRun = false, user = 7) {
    const runId = ++sequence;
    function host(op, raw) {
      const a = JSON.parse(raw);
      calls.push([op, a]);
      const bucket = state.get(user) ?? new Map();
      state.set(user, bucket);
      let ok;
      try {
        switch (op) {
          case 'heartbeat': ok = {cancelled: options.cancel?.(calls, a) ?? false}; break;
          case 'cancelled': ok = false; break;
          case 'log': ok = null; break;
          case 'locks.acquire': ok = !locks.has(a.name); if (ok) locks.set(a.name, runId); break;
          case 'locks.release': ok = locks.get(a.name) === runId; if (ok) locks.delete(a.name); break;
          case 'store.get': ok = Object.fromEntries(a.keys.filter(k => bucket.has(k)).map(k => [k, bucket.get(k)])); break;
          case 'store.set': if (!dryRun) for (const [k,v] of Object.entries(a.entries)) bucket.set(k,v); ok = {}; break;
          case 'store.delete': if (!dryRun) for (const k of a.keys) bucket.delete(k); ok = {}; break;
          case 'playlists.list': ok = playlists.map((_, i) => ({id:i+1})); break;
          case 'channels.list': assert.ok(playlists[a.playlist_id - 1]); ok = playlists[a.playlist_id-1].filter(r => r.id > (a.after_id ?? 0) && (!a.enabled || r.enabled)).slice(0, Math.min(2,a.limit)); break;
          case 'epgs.list': ok = [...guides.keys()].map(id => ({id, uuid:`guide-${id}`})); break;
          case 'epgs.channels': assert.ok(guides.has(a.epg_id)); ok = {channels: mappings[a.epg_id-1].filter(r=>r.id > (a.after_id ?? 0)).slice(0,Math.min(1,a.limit))}; break;
          case 'epgs.programmes': {
            assert.ok(guides.has(a.epg_id)); assert.ok(a.channel_ids?.length);
            const status=options.readStatus?.(a);
            if (status) { ok={status,programmes:[],next:null}; break; }
            const rows = guides.get(a.epg_id).map((programme,i) => ({id:i+1,hash:hash(programme),programme})).filter(r => a.channel_ids.includes(r.programme.channel) && r.id > (a.after_id ?? 0));
            const page = rows.slice(0,Math.min(options.pageSize ?? 2,a.limit));
            ok = {status:'ok',next:rows.length > page.length ? page.at(-1).id : null,programmes:page}; break;
          }
          case 'epgs.updateProgrammes': {
            const rows = guides.get(a.epg_id);
            if (intercept) { const fn = intercept; intercept = null; fn(rows); }
            options.eachUpdate?.(rows);
            const stale = a.patches.some(p => !rows[p.id-1] || hash(rows[p.id-1]) !== p.hash);
            if (!stale && !dryRun) for (const p of a.patches) {
              assert.ok(Object.keys(p.changes).every(k => ['desc','category','images','icon'].includes(k)));
              Object.assign(rows[p.id-1], p.changes);
            }
            if (!stale && !dryRun) options.afterUpdate?.(rows);
            ok = {status:stale?'stale':'applied', updated:stale || dryRun?0:a.patches.length,dry_run:dryRun}; break;
          }
          case 'tmdb.info': ok = {configured:options.configured ?? true,language:'en-US'}; break;
          case 'tmdb.get': {
            assert.equal(a.query.api_key, undefined);
            const data = options.tmdb?.(a.path,a.query) ?? (a.path.startsWith('/search/') ? {results:[],total_pages:1} : null);
            ok = data?.response ?? {ok:data !== null,status:data === null ? 404 : 200,data}; break;
          }
          default: assert.fail(`Unexpected host operation: ${op}`);
        }
        return JSON.stringify({ok});
      } catch (e) {
        if (e instanceof assert.AssertionError) throw e;
        return JSON.stringify({error:e.message});
      }
    }
    const realm = vm.createContext({__host:host});
    vm.runInContext(prelude, realm);
    // Run an actual ES module with the same exports/arguments as the host.
    const module = new vm.SourceTextModule(script, {context:realm});
    return (async () => {
      await module.link(() => { throw Error('Unexpected import'); });
      await module.evaluate();
      const info = realm.__makeContext({plugin:{id:manifest.id}, settings, dryRun, user:user && {id:user}});
      try {
        const result = action === 'epg.cache.generated' ? module.namespace.runHook(action,input,info) : module.namespace.runAction(action,input,info);
        return JSON.parse(realm.__normalizeResult(await result));
      } catch (error) {
        if (realm.__isCancelled(error)) return {status:'cancelled'};
        throw error;
      } finally {
        for (const [name,id] of locks) if (id === runId) locks.delete(name);
      }
    })();
  }
  return {run,guides,calls,locks,state,manifest};
}

const settings = {map_genres_to_kodi_guide_genres:true,map_genres_to_epg_categories:true};
const provider = (path, q) => {
  if (path === '/search/movie' && q.query === 'Lantern') return {results:[movie(8,'Lantern',1998),movie(9,'Lantern',2020)],total_pages:1};
  if (path === '/movie/9') return movie(9,'Lantern',2020,{overview:'The river lights up.',genres:[{name:'Comedy'},{name:'Drama'}]});
  if (path === '/movie/9/images') return {posters:[{...poster,file_path:'/not-a-poster.jpg',width:1000},poster],backdrops:[backdrop]};
};

test('manifest accepts 2.1 and maps supported action/setting fields without unsupported endpoints', async () => {
  const {manifest:m} = await scenario([]);
  assert.equal(m.api_version,'2.1.0'); assert.equal(m.id,'epg-enricher'); assert.equal(m.entrypoint,'plugin.js');
  assert.equal(m.api_endpoints,undefined); assert.equal(m.schema,undefined);
  assert.deepEqual(m.actions.map(a => a.id),['enrich_epg','health_check','clear_state']);
  assert.deepEqual(m.hooks,['epg.cache.generated']);
  assert.equal(m.actions[0].fields[0].type,'model_select');
  assert.deepEqual([...m.permissions].sort(),['db_read','db_write','hook_subscriptions','plugin_state','queue_jobs','tmdb']);
});

test('manual enrichment joins owned enabled mappings, uses production year, writes roles with hash and leaves protected sources', async () => {
  const s = await scenario([[work('Lantern',{production_year:2020,icon:'https://guide.test/primary.jpg'}),work('Lantern',{channel:'other'})],[work('Lantern',{channel:'second',production_year:2020})]], {tmdb:provider});
  const r = await s.run('enrich_epg',undefined,settings);
  assert.equal(r.success,true,r.summary); assert.equal(r.data.programmes_updated,2);
  const [p,other] = s.guides.get(1);
  assert.equal(other.desc,''); assert.equal(p.desc,'The river lights up.'); assert.equal(p.category,'Comedy-Drama');
  assert.equal(p.icon,'https://guide.test/primary.jpg');
  assert.deepEqual(p.images,[]); // A wide addition would replace this icon in the Xtream guide.
  const second=s.guides.get(2)[0];
  assert.deepEqual(second.images.map(i=>[i.type,i.width,i.height]),[['poster',600,900],['backdrop',1280,720]]);
  assert.equal(second.icon,'https://image.tmdb.org/t/p/w500/poster.jpg');
  const rerun = await s.run('enrich_epg',undefined,settings); assert.equal(rerun.data.programmes_updated,0);
  assert.equal((await s.run('enrich_epg',{playlist_id:2})).success,false);
});

test('no popularity tie breaker, loose title, wrong year, or other media type wins on ambiguous evidence', async () => {
  const examples = ['Mirror','Signal','North (2020)','All In - Bundesliga'];
  const s = await scenario([examples.map(t=>work(t))],{tmdb:(p,q)=>{
    const hits = {Mirror:[movie(2,'Mirror'),movie(3,'Mirror',2020,{popularity:100})],Signal:[movie(4,'Signal Hill')],North:[movie(5,'North',1999)],'All In - Bundesliga':[movie(6,'All In')]};
    if(p==='/search/movie') return {results:hits[q.query]??[],total_pages:1};
    if(p==='/search/tv' && q.query==='Mirror') return {results:[tv(31,'Mirror')],total_pages:1};
  }});
  const r=await s.run('enrich_epg',undefined,settings); assert.equal(r.success,true,r.summary);
  assert.deepEqual(s.guides.get(1).map(p=>p.category),['','','','Sport']); // Plugin.php KODI_GUIDE_GENRE_MAP maps Sports to Sport.
  assert.ok(s.guides.get(1).every(p=>!p.desc && !p.images.length));
});

test('season/episode subtitle disambiguates TV and uses a still without replacing source text', async () => {
  const s = await scenario([[work('Fire Watch',{desc:'Guide synopsis', subtitle:'Crossing', episode_nums:[{system:'xmltv_ns',value:'0.1.'}]})]],{tmdb:(p,q)=>{
    if(p==='/search/tv') return {results:[tv(1,'Fire Watch'),tv(2,'Fire Watch')],total_pages:1};
    if(p==='/tv/1/season/1/episode/2') return {season_number:1,episode_number:2,name:'Wrong Episode'};
    if(p==='/tv/2/season/1/episode/2') return {season_number:1,episode_number:2,name:'Crossing',overview:'Episode synopsis',still_path:'/still.jpg',images:{stills:[{...backdrop,file_path:'/still.jpg'}]}};
    if(p==='/tv/2') return tv(2,'Fire Watch',{overview:'Series synopsis'});
    if(p==='/tv/2/images') return {posters:[poster],backdrops:[backdrop]};
  }});
  const r=await s.run('enrich_epg'); assert.equal(r.success,true,r.summary);
  const p=s.guides.get(1)[0]; assert.equal(p.desc,'Guide synopsis');
  assert.deepEqual(p.images.map(i=>i.type),['poster','backdrop','still']);
  assert.equal(s.calls.some(([op,a])=>op==='tmdb.get' && a.path==='/search/movie'),false);
});

test('artwork-only opt-in replaces roles and never text or unrelated roles', async () => {
  const images=[{type:'poster',url:'https://guide.test/old.jpg',width:400,height:600,orient:'P',size:1},{type:'person',url:'https://guide.test/actor.jpg',width:300,height:500,orient:'P',size:1}];
  const s = await scenario([[work('Lantern',{production_year:2020,category:'Provider',desc:'Provider text',images,icon:images[0].url})]],{tmdb:provider});
  assert.equal((await s.run('enrich_epg',undefined,{...settings,replace_existing_artwork:true})).success,true);
  const p=s.guides.get(1)[0]; assert.equal(p.category,'Provider'); assert.equal(p.desc,'Provider text');
  assert.deepEqual(p.images.map(i=>i.url),['https://guide.test/actor.jpg','https://image.tmdb.org/t/p/w500/poster.jpg','https://image.tmdb.org/t/p/w1280/backdrop.jpg']);
  assert.equal(p.icon,'https://image.tmdb.org/t/p/w500/poster.jpg');
});

test('stale patch is recalculated from the rebuilt cache; hook honours scope and restores dropped enrichment', async () => {
  const s=await scenario([[work('Lantern',{production_year:2020})],[work('Lantern',{channel:'second',production_year:2020})]],{tmdb:provider,beforeUpdate:rows=>rows.splice(0,1,work('Different Work'),work('Lantern',{production_year:2020}))});
  const r=await s.run('enrich_epg'); assert.equal(r.success,true,r.summary);
  assert.equal(s.guides.get(1)[0].desc,''); assert.equal(s.guides.get(1)[1].desc,'The river lights up.');
  s.guides.set(1,[work('Lantern',{production_year:2020})]);
  const hook={epg_id:1,user_id:7,playlist_ids:[1]};
  assert.equal((await s.run('epg.cache.generated',{...hook,user_id:8})).success,false);
  await s.run('epg.cache.generated',hook,{auto_run_playlists:[2]}); assert.equal(s.guides.get(1)[0].desc,'');
  await s.run('epg.cache.generated',hook,{auto_run_on_cache:false}); assert.equal(s.guides.get(1)[0].desc,'');
  const before=s.calls.filter(([op])=>op==='tmdb.get').length;
  const after=await s.run('epg.cache.generated',hook,{auto_run_playlists:[1]}); assert.equal(after.success,true,after.summary);
  assert.equal(s.guides.get(1)[0].desc,'The river lights up.');
  assert.equal(s.calls.filter(([op])=>op==='tmdb.get').length,before);
});

test('dry run validates patches without edits, cancellation stops before write, and a fresh run succeeds', async () => {
  let cancel=false;
  const s=await scenario([[work('Lantern',{production_year:2020})]],{tmdb:provider,cancel:(_,beat)=>cancel && beat.message==='Validating and applying programme changes.'});
  assert.equal((await s.run('enrich_epg',undefined,{},true)).success,true);
  assert.equal(s.guides.get(1)[0].desc,''); assert.equal(s.state.get(7).size,0);
  assert.ok(s.calls.some(([op])=>op==='epgs.updateProgrammes'));
  const before=s.calls.length;
  cancel=true; assert.equal((await s.run('enrich_epg')).status,'cancelled');
  assert.equal(s.guides.get(1)[0].desc,''); assert.equal(s.locks.size,0);
  assert.ok(s.calls.slice(before).some(([op,a])=>op==='tmdb.get' && a.path==='/movie/9/images'));
  assert.equal(s.calls.slice(before).some(([op])=>op==='epgs.updateProgrammes' || op==='store.set'),false);
  cancel=false; assert.equal((await s.run('enrich_epg')).success,true);
  assert.equal(s.guides.get(1)[0].desc,'The river lights up.');
});

test('clear state is user scoped and guarded; health reads config and cache, not provider', async () => {
  const s=await scenario([[work('Lantern',{production_year:2020})]],{tmdb:provider});
  await s.run('enrich_epg');
  const n=s.calls.filter(([op])=>op==='tmdb.get').length;
  const health=await s.run('health_check',{}); assert.equal(health.data.tmdb_configured,true); assert.ok(health.data.tmdb_cache_entries>0);
  const lock=s.calls.find(([op])=>op==='locks.acquire')[1].name;
  s.locks.set(lock,0);
  assert.equal((await s.run('clear_state',{})).status,'busy');
  assert.equal((await s.run('enrich_epg')).status,'busy');
  s.locks.delete(lock);
  await s.run('clear_state',{}, {}, false, 8);
  assert.ok((await s.run('health_check',{})).data.tmdb_cache_entries>0);
  await s.run('clear_state',{}, {}, true); assert.ok((await s.run('health_check',{})).data.tmdb_cache_entries>0);
  await s.run('clear_state',{}); assert.equal((await s.run('health_check',{})).data.tmdb_cache_entries,0);
  assert.equal(s.calls.filter(([op])=>op==='tmdb.get').length,n);
});

test('temporary provider failure is not cached as no match; missing config is diagnosed', async () => {
  let outage=true;
  const s=await scenario([[work('Lantern',{production_year:2020})]],{tmdb:(p,q)=>outage?{response:{status:429,ok:false,data:{secret:'do not echo'}}}:provider(p,q)});
  const r=await s.run('enrich_epg'); assert.equal(r.success,false); assert.doesNotMatch(JSON.stringify(r),/do not echo/); assert.equal(s.guides.get(1)[0].desc,'');
  outage=false; assert.equal((await s.run('enrich_epg')).success,true); assert.equal(s.guides.get(1)[0].desc,'The river lights up.');
  const unconfigured=await scenario([[work('Lantern')]],{configured:false});
  const h=await unconfigured.run('health_check',{}); assert.equal(h.data.tmdb_configured,false);
  assert.equal((await unconfigured.run('enrich_epg')).success,false);
  assert.equal(unconfigured.calls.some(([op])=>op==='tmdb.get'),false);
});

test('locale-qualified alternative titles and explicit XMLTV identifiers resolve without unsafe fallback', async () => {
  const s = await scenario([[work('Laterne',{production_year:2020}),
    work('Unrelated Display Title',{urls:[{system:'imdb',value:'https://www.imdb.com/title/tt1234/'}]}),
    work('Conflict',{urls:[{system:'imdb',value:'https://www.imdb.com/title/tt1234/'},{system:'tmdb',value:'https://www.themoviedb.org/movie/444'}]})]],{tmdb:(path,q)=>{
    assert.equal(q.language,path.endsWith('/images') ? null : 'de-DE');
    if(path==='/search/movie') return {results:[movie(9,'Lantern')],total_pages:1};
    if(path==='/movie/9/alternative_titles') return {titles:[{title:'Laterne',iso_3166_1:'DE'}]};
    if(path==='/find/tt1234') return {movie_results:[movie(9,'Lantern')],tv_results:[]};
    return provider(path,q);
  }});
  const r = await s.run('enrich_epg',undefined,{tmdb_language:'de-DE'});
  assert.equal(r.success,true,r.summary);
  assert.deepEqual(s.guides.get(1).map(p=>p.desc),['The river lights up.','The river lights up.','']);
});

test('wrong episode numbering does not replace episode text or prevent independently matched series art', async () => {
  const s = await scenario([[work('Fire Watch',{subtitle:'The actual episode',episode_num:'S01E02'})]],{tmdb:(p,q)=>{
    if(p==='/search/tv') return {results:[tv(1,'Fire Watch')],total_pages:1};
    if(p==='/tv/1/season/1/episode/2') return {season_number:1,episode_number:2,name:'Wrong Episode',overview:'Wrong plot',images:{stills:[{...backdrop,file_path:'/wrong.jpg'}]}};
    if(p==='/tv/1') return tv(1,'Fire Watch',{overview:'Series synopsis'});
    if(p==='/tv/1/images') return {posters:[poster],backdrops:[backdrop]};
  }});
  const r=await s.run('enrich_epg'); assert.equal(r.success,true,r.summary);
  const p=s.guides.get(1)[0]; assert.equal(p.desc,'Series synopsis');
  assert.deepEqual(p.images.map(i=>i.type),['poster','backdrop']);
});

test('a same-name cohort resolves only with strong independent synopsis evidence', async () => {
  const overview='Close friends cross northern mountains hunting stolen lanterns before winter storms arrive.';
  const s=await scenario([[work('Beacon',{desc:overview})]],{tmdb:(p,q)=>{
    if(p==='/search/movie') return {results:[movie(1,'Beacon'),movie(2,'Beacon')],total_pages:1};
    if(p==='/movie/1') return movie(1,'Beacon',2020,{overview});
    if(p==='/movie/2') return movie(2,'Beacon',2020,{overview:'Sailors navigate dangerous waters along an unknown coast.'});
    if(p==='/movie/1/images') return {posters:[poster],backdrops:[backdrop]};
  }});
  const r=await s.run('enrich_epg'); assert.equal(r.success,true,r.summary);
  assert.equal(s.guides.get(1)[0].desc,overview);
  assert.deepEqual(s.guides.get(1)[0].images.map(i=>i.type),['poster','backdrop']);
});

test('lookup limit preserves committed work and a fresh invocation completes remaining programmes', async () => {
  const rows=Array.from({length:28},(_,i)=>work(`Lantern ${i+1}`,{production_year:2020}));
  const s=await scenario([rows],{tmdb:(p,q)=>{
    if(p==='/search/movie') return {results:[movie(+q.query.split(' ').at(-1),q.query)],total_pages:1};
    if(/^\/movie\/\d+$/.test(p)) return movie(+p.split('/').at(-1),`Lantern ${p.split('/').at(-1)}`,2020,{overview:'Found'});
  }});
  const config={enrich_posters:false,enrich_backdrops:false};
  const partial=await s.run('enrich_epg',undefined,config);
  assert.equal(partial.success,false); assert.match(partial.summary,/budget/i);
  assert.ok(rows.some(p=>p.desc==='Found')); assert.ok(rows.some(p=>!p.desc));
  const continued=await s.run('enrich_epg',undefined,config);
  assert.equal(continued.success,true,continued.summary);
  assert.ok(rows.every(p=>p.desc==='Found'));
});

test('an all-disabled run makes no provider calls, and local category detection is explicit', async () => {
  const s=await scenario([[work('Bundesliga Live'),work('Marschmusik',{category:'Darts'})]]);
  const off={enrich_from_tmdb:false, map_genres_to_epg_categories:true, enrich_categories:false};
  assert.equal((await s.run('enrich_epg',undefined,off)).data.programmes_updated,0);
  assert.equal((await s.run('enrich_epg',undefined,{...off,enrich_categories:true})).data.programmes_updated,1);
  assert.deepEqual(s.guides.get(1).map(p=>p.category),['Sports','Darts']);
  assert.equal(s.calls.some(([op])=>op.startsWith('tmdb.')),false);
});

test('a provider film with subtitle needs complete TV absence and full film title evidence', async () => {
  const rows=[work('The Voyage',{subtitle:'Lost Compass',episode_num:'MV0000001234',production_year:2020}),
    work('The Crossing',{subtitle:'Unknown Island',episode_num:'MV0000003333',production_year:2020})];
  const s=await scenario([rows],{tmdb:(p,q)=>{
    if(p==='/search/tv' && q.query==='The Crossing') return {results:[tv(31,'The Crossing'),tv(32,'The Crossing')],total_pages:1};
    if(p==='/search/movie') return {results:[movie(7,q.query)],total_pages:1};
    if(p==='/movie/7') return movie(7,'The Voyage - Lost Compass',2020,{overview:'A missing compass.'});
    if(p==='/tv/31' || p==='/tv/32') return tv(+p.split('/').at(-1),'The Crossing');
  }});
  const r=await s.run('enrich_epg',undefined,{enrich_posters:false,enrich_backdrops:false});
  assert.equal(r.success,true,r.summary);
  assert.deepEqual(rows.map(p=>p.desc),['A missing compass.','']);
  assert.equal(s.calls.some(([op,a])=>op==='tmdb.get' && a.path==='/search/movie' && a.query.query==='The Crossing - Unknown Island'),false);
});

test('keyword titles require independent synopsis evidence before artwork is written', async () => {
  const overview='Leagues gather talented players near Wembley celebrating a historic victory together.';
  const rows=[work('Bundesliga Special',{desc:overview}),work('Bundesliga Special',{desc:'Action film about an unrelated wedding.'})];
  const s=await scenario([rows],{tmdb:(p,q)=>{
    if(p==='/search/tv') return {results:[tv(55,'Bundesliga Special')],total_pages:1};
    if(p==='/tv/55') return tv(55,'Bundesliga Special',{overview});
    if(p==='/tv/55/images') return {posters:[poster]};
  }});
  const r=await s.run('enrich_epg',undefined,settings); assert.equal(r.success,true,r.summary);
  assert.equal(rows[0].images.length,1); assert.equal(rows[1].images.length,0);
  assert.deepEqual(rows.map(p=>p.category),['Sport','Sport']);
});

test('continuous stale cache retries are bounded, never commit, and can restart', async () => {
  let churn = true;
  const rows=[work('Lantern',{production_year:2020})];
  const s=await scenario([rows],{tmdb:provider,eachUpdate:rows=>{if(churn) rows[0].start = (rows[0].start ?? 0)+1;}});
  const r=await s.run('enrich_epg');
  assert.equal(r.success,false); assert.equal(r.data.guides[0].status,'stale');
  assert.equal(s.calls.filter(([op])=>op==='epgs.updateProgrammes').length,3);
  assert.equal(rows[0].desc,''); assert.equal(s.locks.size,0);
  churn=false;
  assert.equal((await s.run('enrich_epg')).success,true);
  assert.equal(rows[0].desc,'The river lights up.');
});

test('an unbuilt guide is reported and never read as an empty successful result', async () => {
  let blocked=true;
  const rows=[work('Lantern',{production_year:2020})];
  const s=await scenario([rows],{tmdb:provider,readStatus:()=>blocked?'unavailable':null});
  const r=await s.run('enrich_epg'); assert.equal(r.success,false); assert.equal(r.data.guides[0].status,'unavailable');
  assert.equal(s.calls.some(([op])=>op==='epgs.updateProgrammes' || op==='tmdb.get'),false);
  blocked=false;
  const hook=await s.run('epg.cache.generated',{epg_id:1,user_id:7,playlist_ids:[1]});
  assert.equal(hook.success,true,hook.summary); assert.equal(rows[0].desc,'The river lights up.');
});

test('artwork-only replacement leaves an existing primary whose role is not requested', async () => {
  const primary={url:'https://guide.test/landscape.jpg',type:'backdrop',width:1600,height:900,orient:'L',size:1};
  const s=await scenario([[work('Lantern',{production_year:2020,icon:primary.url,images:[primary]})]],{tmdb:provider});
  const r=await s.run('enrich_epg',undefined,{replace_existing_artwork:true,enrich_backdrops:false});
  assert.equal(r.success,true,r.summary);
  const p=s.guides.get(1)[0];
  assert.equal(p.icon,primary.url); assert.deepEqual(p.images.map(i=>i.type),['backdrop','poster']);
});

test('malformed provider success and incomplete identity pages never become durable false misses', async () => {
  let bad=true;
  const s=await scenario([[work('Lantern',{production_year:2020})]],{tmdb:(p,q)=>{
    if(bad && p==='/search/movie') return {results:'not a list',total_pages:1};
    return provider(p,q);
  }});
  assert.equal((await s.run('enrich_epg')).success,false);
  bad=false;
  const r=await s.run('enrich_epg'); assert.equal(r.success,true,r.summary);
  assert.equal(s.guides.get(1)[0].desc,'The river lights up.');

  const partial=await scenario([[work('Lantern',{production_year:2020})]],{tmdb:(p,q)=>{
    if(p==='/search/movie') return {results:[movie(9,'Lantern')],total_pages:4};
    return provider(p,q);
  }});
  assert.equal((await partial.run('enrich_epg')).success,true);
  assert.equal(partial.guides.get(1)[0].desc,'');
});

test('typed details backdrop fills missing art when list is empty, but unverified geometry never replaces existing artwork', async () => {
  const primary={url:'https://guide.test/landscape.jpg',type:'backdrop',width:1600,height:900,orient:'L',size:1};
  const rows=[work('Lantern',{production_year:2020}), work('Lantern',{production_year:2020,icon:primary.url,images:[primary]})];
  const s=await scenario([rows],{tmdb:(p,q)=> p==='/movie/9' ? movie(9,'Lantern',2020,{backdrop_path:'/detail.jpg'}) :
    p==='/movie/9/images' ? {posters:[],backdrops:[]} : provider(p,q)});
  const r=await s.run('enrich_epg',undefined,{replace_existing_artwork:true,enrich_posters:false});
  assert.equal(r.success,true,r.summary);
  assert.deepEqual(rows[0].images.map(i=>[i.type,i.url]),[['backdrop','https://image.tmdb.org/t/p/w1280/detail.jpg']]);
  assert.equal(rows[0].icon,'');
  assert.deepEqual(rows[1].images,[primary]); assert.equal(rows[1].icon,primary.url);
});

test('locale mismatch falls back to the series overview while retaining the validated episode still', async () => {
  const rows=[work('Fire Watch',{subtitle:'Crossing',episode_num:'S01E02'})];
  const s=await scenario([rows],{tmdb:p=>{
    if(p==='/search/tv') return {results:[tv(1,'Fire Watch')],total_pages:1};
    if(p==='/tv/1') return tv(1,'Fire Watch',{overview:'Eine Übersicht über die Serie.'});
    if(p==='/tv/1/season/1/episode/2') return {season_number:1,episode_number:2,name:'Crossing',
      overview:'This is the story of a worker who goes to town with a friend, and this is what they find.',still_path:'/crossing.jpg'};
  }});
  const r=await s.run('enrich_epg',undefined,{tmdb_language:'de-DE',enrich_posters:false});
  assert.equal(r.success,true,r.summary);
  assert.equal(rows[0].desc,'Eine Übersicht über die Serie.');
  assert.deepEqual(rows[0].images.map(i=>[i.type,i.url]),[['still','https://image.tmdb.org/t/p/w780/crossing.jpg']]);
  assert.equal(rows[0].icon,'');
});

test('a verified translated rival ties an exact primary title', async () => {
  for (const rival of ['translated','unrelated','malformed',null]) {
    const rows=[work('Twin Horizon',{production_year:2010})];
    const s=await scenario([rows],{tmdb:p=>{
      if(p==='/search/tv') return {results:[tv(1,'Twin Horizon'),...(rival?[tv(2,'別の表題')]:[])],total_pages:1};
      if(p==='/tv/1') return tv(1,'Twin Horizon',{overview:'First series synopsis'});
      if(p==='/tv/2') return tv(2,'別の表題',{overview:'Second series synopsis'});
      if(p==='/tv/2/alternative_titles') return {results:[]};
      if(p==='/tv/2/translations') return rival==='malformed' ? {} : {translations:[{iso_639_1:'en',iso_3166_1:'US',data:{name:rival==='translated'?'Twin Horizon':'Other Horizon'}}]};
    }});
    const r=await s.run('enrich_epg',undefined,{enrich_posters:false,enrich_backdrops:false});
    assert.equal(r.success,true,r.summary);
    assert.equal(rows[0].desc,rival==='translated'||rival==='malformed'?'':'First series synopsis',String(rival));
  }
});

test('only a confirmed absent or different episode rules out a TV rival', async () => {
  for (const answer of ['missing numbers','wrong numbers','missing title','equal','different','not found','no rival']) {
    const rows=[work('Twin Horizon',{episode_num:'S01E02',subtitle:'Crossing'})];
    const s=await scenario([rows],{tmdb:p=>{
      if(p==='/search/tv') return {results:[...(answer==='no rival'?[]:[tv(1,'Twin Horizon')]),tv(2,'Twin Horizon')],total_pages:1};
      if(p==='/tv/1/season/1/episode/2') {
        if(answer==='not found') return null;
        if(answer==='missing numbers') return {name:'Crossing'};
        if(answer==='missing title') return {season_number:1,episode_number:2};
        return {season_number:1,episode_number:answer==='wrong numbers'?3:2,name:answer==='different'?'Different':'Crossing'};
      }
      if(p==='/tv/2/season/1/episode/2') return {season_number:1,episode_number:2,name:'Crossing',overview:'Second episode synopsis'};
      if(p==='/tv/1' || p==='/tv/2') return tv(+p.at(-1),'Twin Horizon');
    }});
    const r=await s.run('enrich_epg',undefined,{enrich_posters:false,enrich_backdrops:false});
    assert.equal(r.success,true,r.summary);
    assert.equal(rows[0].desc,['different','not found','no rival'].includes(answer)?'Second episode synopsis':'',answer);
  }
});

test('country production headers reject the wrong film year without treating plot dates as evidence', async () => {
  const rows=['US 2020 A fishery closes after a storm.','US / GB 2020 A fishery closes after a storm.',
    'US 1999 A fishery closes after a storm.','In 2020 a fishery closes after a storm.'].map(desc=>work('Harbour',{desc}));
  const s=await scenario([rows],{tmdb:p=>{
    if(p==='/search/movie') return {results:[movie(6,'Harbour',1999)],total_pages:1};
    if(p==='/movie/6') return movie(6,'Harbour',1999,{genres:[{name:'Horror'}]});
    if(p==='/movie/6/images') return {posters:[poster],backdrops:[backdrop]};
  }});
  assert.equal((await s.run('enrich_epg')).success,true);
  assert.deepEqual(rows.map(p=>[p.category,p.images.length]),[['',0],['',0],['Horror',2],['Horror',2]]);
});

test('source wide stays the guide backdrop and display icon without either overwrite opt-in', async () => {
  const primary={url:'https://guide.test/provider.jpg',type:'',width:960,height:540,orient:'L',size:3};
  const rows=[work('Lantern',{production_year:2020,icon:primary.url,images:[primary]}),
    work('Lantern',{production_year:2020,images:[primary]}),work('Lantern',{production_year:2020})];
  const s=await scenario([rows],{tmdb:provider});
  const r=await s.run('enrich_epg'); assert.equal(r.success,true,r.summary);
  assert.equal(rows[0].icon,primary.url);
  assert.deepEqual(rows[0].images,[primary]); // The only eligible wide/backdrop stays the provider image.
  assert.deepEqual(rows[1].images.map(i=>i.type),['','poster']);
  assert.equal(rows[2].icon,'https://image.tmdb.org/t/p/w500/poster.jpg');
  assert.deepEqual(rows[2].images.map(i=>i.type),['poster','backdrop']);
});

test('missing valid localized poster triggers one unfiltered request before filling primary', async () => {
  const rows=[work('Lantern',{production_year:2020}),work('Lantern',{production_year:2020})];
  const s=await scenario([rows],{tmdb:(p,q)=>p==='/movie/9/images'
    ? q.include_image_language ? {posters:[{...poster,width:1000}],backdrops:[backdrop]}
      : {posters:[{...poster,file_path:'/fr.jpg',iso_639_1:'fr'}]}
    : provider(p,q)});
  const r=await s.run('enrich_epg',undefined,{tmdb_language:'ja-JP'}); assert.equal(r.success,true,r.summary);
  assert.ok(rows.every(p=>p.icon==='https://image.tmdb.org/t/p/w500/fr.jpg'));
  const queries=s.calls.filter(([op,a])=>op==='tmdb.get' && a.path==='/movie/9/images').map(([,a])=>a.query);
  assert.deepEqual(queries,[{language:null,include_image_language:'ja,en,null'},{language:null}]); // null suppresses the host default language.
});

test('rerun advances past uncached search pages and reevaluates a replaced prefix row', async () => {
  const rows=[...Array.from({length:39},(_,i)=>work(`Unmatched ${i+1}`)),work('Lantern',{production_year:2020})];
  const huge=Array.from({length:20},(_,i)=>({id:i+100,title:`Different ${i}`,name:`Different ${i}`,overview:'Long but valid synopsis. '.repeat(45)}));
  const s=await scenario([rows],{pageSize:100,tmdb:(p,q)=>p.startsWith('/search/') && q.query.startsWith('Unmatched ')
    ? {results:huge,total_pages:1} : provider(p,q)});
  const config={enrich_posters:false,enrich_backdrops:false};
  const first=await s.run('enrich_epg',undefined,config);
  assert.equal(first.success,false); assert.match(first.summary,/budget/i); assert.equal(rows.at(-1).desc,'');
  rows[0]=work('Lantern',{production_year:2020}); // A rebuild can reuse row ID 1.
  const second=await s.run('enrich_epg',undefined,config);
  assert.equal(second.success,true,second.summary);
  assert.equal(rows[0].desc,'The river lights up.'); assert.equal(rows.at(-1).desc,'The river lights up.');
  assert.ok(rows.slice(1,-1).every(p=>p.desc===''));
});

test('a budget stop in dry run never records progress and clear state discards real continuation', async () => {
  const rows=[...Array.from({length:39},(_,i)=>work(`Unmatched ${i+1}`)),work('Lantern',{production_year:2020})];
  const huge=Array.from({length:20},(_,i)=>({id:i+100,title:`Different ${i}`,name:`Different ${i}`,overview:'Long but valid synopsis. '.repeat(45)}));
  const s=await scenario([rows],{pageSize:100,tmdb:(p,q)=>p.startsWith('/search/') && q.query.startsWith('Unmatched ')
    ? {results:huge,total_pages:1} : provider(p,q)});
  const config={enrich_posters:false,enrich_backdrops:false};
  const attempt = dryRun => s.run('enrich_epg',undefined,config,dryRun);
  for (const dryRun of [true,false]) {
    const r=await attempt(dryRun); assert.equal(r.success,false); assert.match(r.summary,/budget/i);
    if (dryRun) assert.equal(s.state.get(7).size,0);
  }
  assert.equal((await s.run('clear_state',{})).success,true);
  const again=await attempt(false); assert.equal(again.success,false); assert.match(again.summary,/budget/i);
  assert.equal(rows.at(-1).desc,'');
  assert.equal((await attempt(false)).success,true);
  assert.equal(rows.at(-1).desc,'The river lights up.');
});

const descriptionsOnly={enrich_categories:false,enrich_posters:false,enrich_backdrops:false};

async function aliasBudgetFixture({count=10, large=true, fail=false, ...options}={}) {
  const rows=Array.from({length:count},(_,i)=>work(`Lantern ${i+1}`,{production_year:2020}));
  const aliases=Array.from({length:large?100:1},(_,i)=>({iso_3166_1:'US',title:`Other ${i} ${'Long regional title '.repeat(14)}`}));
  const translations=Array.from({length:large?100:1},(_,i)=>({iso_639_1:'en',iso_3166_1:'US',data:{name:`Other ${i}`,overview:'Other synopsis. '.repeat(17)}}));
  return {...await scenario([rows],{pageSize:100,...options,tmdb:(p,q)=>{
    if(q.query==='Rebuilt title') return {results:[],total_pages:1};
    const n=Number(q.query?.split(' ').at(-1));
    if(p==='/search/movie') return {results:[movie(n,q.query)],total_pages:1};
    if(p==='/search/tv') return {results:Array.from({length:4},(_,i)=>tv(10*n+i,`Rival ${n}-${i}`,{first_air_date:'2020-03-01'})),total_pages:1};
    if(p.endsWith('/alternative_titles')) return {results:aliases};
    if(p.endsWith('/translations')) return fail && p==='/tv/70/translations' ? {response:{ok:false,status:503}} : {translations};
    if(/^\/movie\/\d+$/.test(p)) {
      const i=Number(p.split('/').at(-1));
      return movie(i,`Lantern ${i}`,2020,{overview:`Synopsis ${i}`});
    }
  }}), rows};
}

async function budgetAttempt(s, config=descriptionsOnly, dryRun=false) {
  const start=s.calls.length;
  const outcome=await s.run('enrich_epg',undefined,config,dryRun);
  const calls=s.calls.slice(start);
  return {outcome,lookups:calls.filter(([op])=>op==='tmdb.get').length,
    writes:calls.filter(([op])=>op==='epgs.updateProgrammes').length,
    descriptions:s.rows.map(p=>p.desc)};
}

test('ten verified matches with uncached aliases retain decided patches at the lookup budget', async t => {
  const s=await aliasBudgetFixture();
  const attempts=[];
  for(let i=0;i<4;i++) {
    const attempt=await budgetAttempt(s);
    attempts.push(attempt);
    if(attempt.outcome.success) break;
  }
  const [first,second]=attempts;
  const trace=JSON.stringify(attempts.map(({lookups,writes,descriptions})=>[lookups,writes,descriptions.filter(Boolean).length]));
  t.diagnostic(`lookups, patch batches, enriched rows per run: ${trace}`);
  assert.equal(first.outcome.success,false); assert.match(first.outcome.summary,/budget/i);
  assert.equal(first.lookups,75);
  assert.deepEqual(first.descriptions,['Synopsis 1','Synopsis 2','Synopsis 3','Synopsis 4','Synopsis 5','Synopsis 6','','','',''],trace);
  assert.equal(first.outcome.data.programmes_updated,6);
  assert.equal(second.outcome.success,true,second.outcome.summary);
  assert.equal(second.descriptions.filter(Boolean).length,10,trace);
  assert.ok(second.lookups<75);
});

test('budget retry advances with overwrite enabled but reevaluates a row edited after the patch', async () => {
  let edited=false;
  const s=await aliasBudgetFixture({afterUpdate:rows=>{
    if (!edited) { rows[0].title='Lantern 11'; edited=true; }
  }});
  const config={...descriptionsOnly,overwrite_existing:true};
  const first=await budgetAttempt(s,config);
  assert.equal(s.rows[0].title,'Lantern 11');
  assert.equal(first.descriptions[0],'Synopsis 1');
  assert.equal(first.descriptions.filter(Boolean).length,6);
  const second=await budgetAttempt(s,config);
  assert.equal(second.outcome.success,true,second.outcome.summary);
  assert.equal(second.descriptions[0],'Synopsis 11');
  assert.equal(second.descriptions.filter(Boolean).length,10);
  assert.ok(second.lookups<75);
});

test('alias budget controls finish a small batch or resume a cacheable batch', async () => {
  const small=await budgetAttempt(await aliasBudgetFixture({count:6}));
  assert.equal(small.lookups,66); assert.equal(small.outcome.success,true,small.outcome.summary);
  assert.equal(small.descriptions.filter(Boolean).length,6);
  const s=await aliasBudgetFixture({large:false});
  const [first,second]=[await budgetAttempt(s),await budgetAttempt(s)];
  assert.equal(first.lookups,75); assert.match(first.outcome.summary,/budget/i);
  assert.equal(second.outcome.success,true,second.outcome.summary);
  assert.equal(second.descriptions.filter(Boolean).length,10);
  assert.equal(second.lookups,35);
});

test('a budget flush honors cancellation and dry run; provider failures do not flush the group', async () => {
  for(const mode of ['cancel','dry run','provider failure']) {
    const s=await aliasBudgetFixture({fail:mode==='provider failure',
      cancel:(_,beat)=>mode==='cancel' && beat.message==='Validating and applying programme changes.'});
    const {outcome,lookups,writes,descriptions}=await budgetAttempt(s,descriptionsOnly,mode==='dry run');
    assert.ok(descriptions.every(p=>p===''),mode);
    if(mode==='cancel') assert.equal(outcome.status,'cancelled');
    else { assert.equal(outcome.success,false); assert.match(outcome.summary,mode==='dry run'?/budget/i:/lookup failed/i); }
    assert.equal(writes,mode==='dry run'?1:0);
    if(mode==='dry run') { assert.equal(lookups,75); assert.equal(outcome.data.programmes_would_update,6); }
    if (mode==='provider failure') {
      const retry=await budgetAttempt(s);
      assert.match(retry.outcome.summary,/lookup failed/i);
      assert.equal(retry.writes,0);
      assert.ok(retry.descriptions.every(p=>p===''));
    } else assert.equal(s.state.get(7).size,0);
    assert.equal(s.locks.size,0);
  }
});

test('stale budget flush cannot mark rejected patches settled after a rebuild', async () => {
  const s=await aliasBudgetFixture({beforeUpdate:rows=>{ rows[0].title='Rebuilt title'; }});
  const first=await budgetAttempt(s);
  assert.equal(first.outcome.success,false); assert.match(first.outcome.summary,/budget/i);
  assert.equal(first.writes,1); assert.ok(first.descriptions.every(p=>!p));
  const next=await budgetAttempt(s);
  assert.equal(next.descriptions[0],'');
  assert.ok(next.descriptions.slice(1).some(Boolean));
  const last=await budgetAttempt(s);
  assert.equal(last.outcome.success,true,last.outcome.summary);
  assert.equal(last.descriptions[0],''); assert.equal(last.descriptions.slice(1).filter(Boolean).length,9);
});
