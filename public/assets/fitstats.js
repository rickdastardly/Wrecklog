/* Fitted ship stats for the killmail page: what the hull does with its modules, rigs, subsystems, charges and drones,
 * flown by a pilot with every skill at V.
 *
 * The maths is EVEShip.fit's dogma engine (MIT licence, Rust compiled to WebAssembly) with its patched copy of CCP's
 * static data. Both load from jsDelivr the first time someone opens "With fit", like three.js does for the 3D viewer,
 * so the server stores and serves nothing new. The engine is pinned to a version this file is written against; the
 * data follows its major version, so a new EVE patch reaches the board without an update of Wrecklog. */

export const ENGINE = 'https://cdn.jsdelivr.net/npm/@eveshipfit/dogma-engine@16.0.0/esf_dogma_engine.js';
export const SDE = 'https://cdn.jsdelivr.net/npm/@eveshipfit/sde@14/dist/sde.dat';

// dogma attribute ids: CCP's, and the engine's own (negative) for what EVE works out in its interface
const A = {
  shield: 263, armor: 265, structure: 9, cap: 482, speed: 37, sig: 552, range: 76, cpu: 48, pg: 11,
  dronebay: 283, bandwidth: 1271, cargo: 38, turrets: 102, launchers: 101,
  targets: -70, cpuFree: -9, pgFree: -10, ehp: -43, dps: -12, alpha: -11, align: -1, capStable: -72, capLasts: -7,
};
const RES = {shield: [271, 274, 273, 272], armor: [267, 270, 269, 268], structure: [113, 110, 109, 111]};   // EM, thermal, kinetic, explosive
const SKILLS = 16;   // inventory category of skills

/** Every published skill in the data, each at level V. Reads the types table of sde.dat (a FlatBuffer, schema
 *  specs/eve.fbs of @eveshipfit/sde: Sde.types is field 1; Type.id 0, category_id 3, published 4). */
export function allSkillsV(bytes) {
  const dv = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const u32 = p => dv.getUint32(p, true), i32 = p => dv.getInt32(p, true), u16 = p => dv.getUint16(p, true);
  const field = (t, i) => { const vt = t - i32(t); return 4 + i * 2 < u16(vt) ? u16(vt + 4 + i * 2) : 0; };
  const root = u32(0), ft = field(root, 1), out = {};
  if (!ft) return out;
  const vec = root + ft + u32(root + ft), n = u32(vec);
  for (let j = 0; j < n; j++) {
    const e = vec + 4 + j * 4, t = e + u32(e), fc = field(t, 3), fp = field(t, 4), fi = field(t, 0);
    if (fi && fc && i32(t + fc) === SKILLS && fp && dv.getUint8(t + fp)) out[i32(t + fi)] = 5;
  }
  return out;
}

/** The ship and what was on it, as the ESI killmail the engine reads. Items inside containers in the cargo are left
 *  out: they were never part of the fit. */
export function killmailOf(k) {
  return {killmail_id: k.id, victim: {ship_type_id: k.ship.id, items: k.items.filter(it => !it.in).map(it => ({
    flag: it.flag, item_type_id: it.id, quantity_destroyed: it.qx || 0, quantity_dropped: it.qd || 0}))}};
}

/** The fitted stats of killmail k (as the page has it), given a loaded engine E and the skills to fly it with.
 *  Modules start in the state EVE gives a fit it imports, but propulsion modules stay off, like the fitting window
 *  shows them, so speed and signature are the ship's own. */
export function compute(E, skills, k) {
  let fit = E.load_esi_killmail(killmailOf(k));
  fit.character = {skills};
  fit = E.post_load(fit);
  const prop = new Set(k.items.filter(it => it.group === 'Propulsion Module').map(it => it.id));
  fit.items.forEach(it => { if (prop.has(it.type_id) && (it.state === 'active' || it.state === 'overload')) it.state = 'online'; });
  const c = E.calculate(fit), at = c.ship.attributes;
  const v = id => { const x = at.get(id); return x && Number.isFinite(x.value) ? x.value : null; };
  const s = {};
  for (const [key, id] of Object.entries(A)) { const x = v(id); if (x != null) s[key] = x; }
  s.resists = {};
  for (const [layer, ids] of Object.entries(RES)) if (ids.every(id => at.has(id))) s.resists[layer] = ids.map(id => (1 - v(id)) * 100);
  if (s.cpu != null && s.cpuFree != null) s.cpuUsed = s.cpu - s.cpuFree;
  if (s.pg != null && s.pgFree != null) s.pgUsed = s.pg - s.pgFree;
  s.propOff = fit.items.some(it => prop.has(it.type_id));
  return s;
}

let ready = null;
/** Load the engine and the data once per page load. */
export function load() {
  if (!ready) ready = (async () => {
    const [E, bytes] = await Promise.all([import(ENGINE), fetch(SDE).then(r => { if (!r.ok) throw new Error('data ' + r.status); return r.arrayBuffer(); })]);
    await E.default();
    const b = new Uint8Array(bytes);
    E.load_sde(b);
    return {E, skills: allSkillsV(b)};
  })().catch(e => { ready = null; throw e; });
  return ready;
}

/** Fitted stats of a killmail, all skills V. */
export async function fitted(k) {
  const {E, skills} = await load();
  return compute(E, skills, k);
}
