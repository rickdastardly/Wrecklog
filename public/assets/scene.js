/* Animated theme backdrops, from EVE-Skillsheet: each theme's official EVE Online screenshot (CCP's own, from its
   image service), slowly drifting, with live light and a running fight drawn on top. app.js loads this file only when
   the backdrop is on (body.thscene, unless the admin turned it off; html.nosc: this visitor turned it off), and
   calls window.essScene() again when the theme changes. "Less motion" (Display settings) or the system setting stills it.
   The effect sprites in fx/ are frames of EVE University's in-game captures (wiki.eveuniversity.org/Visual_effects,
   CC BY-SA 4.0; the game's visuals are CCP's): see fx/CREDITS.txt. */
(function () {
  /* Real ships and real effects for the animated backdrops (round 6g).
     Ships: EVE's own renders from CCP's image server (images.evetech.net, which allows cross-site reads). Each comes on
     a nebula backdrop, so it is cut out here once: the smooth nebula is flood-filled in from the edges and stops at the
     hull's edges, edge pixels are un-mixed from the nebula behind them, specks are dropped. A dark copy makes the wreck.
     Until a render is ready (or if it can't load) the drawn silhouette stands in.
     Effects: frames of EVE University's in-game captures (wiki.eveuniversity.org/Visual_effects, CC BY-SA; the game's
     visuals are CCP's), keyed onto black and kept in fx/ beside this file. */
  var APPBASE = ((document.currentScript && document.currentScript.src) || '').replace(/[^\/]*$/, '');
  var TYPEID = { 'Covetor': 17476, 'Hulk': 22544, 'Mackinaw': 22548, 'Procurer': 17480, 'Retriever': 17478, 'Skiff': 22546, 'Apocalypse': 642, 'Apocalypse Navy Issue': 17726, 'Arazu': 11969, 'Ashimmu': 17922, 'Augoror Navy Issue': 29337, 'Barghest': 33820, 'Basilisk': 11985, 'Bhaalgorn': 17920, 'Damavik': 47269, 'Enforcer': 44995, 'Exequror Navy Issue': 29344, 'Falcon': 11957, 'Federation Navy Comet': 17841, 'Garmur': 33816, 'Gila': 17715, 'Guardian': 11987, 'Hound': 12034, 'Imperial Navy Slicer': 17703, 'Ishtar': 12005, 'Kikimora': 49710, 'Leshak': 47271, 'Machariel': 17738, 'Manticore': 12032, 'Marshal': 44996, 'Megathron': 641, 'Megathron Navy Issue': 17728, 'Nemesis': 11377, 'Nestor': 33472, 'Odysseus': 89607, 'Omen Navy Issue': 17709, 'Orca': 28606, 'Pacifier': 44993, 'Paladin': 28659, 'Panther': 22440, 'Pilgrim': 11965, 'Pioneer': 89240, 'Porpoise': 42244, 'Purifier': 12038, 'Rapier': 11963, 'Rattlesnake': 17918, 'Raven': 638, 'Redeemer': 22428, 'Revenant': 3514, 'Rodiva': 49712, 'Sin': 22430, 'Skybreaker': 54731, 'Stormbringer': 54732, 'Succubus': 17924, 'Tempest': 639, 'Tengu': 29984, 'Thunderchild': 54733, 'Vargur': 28665, 'Vedmak': 47270, 'Vendetta': 42125, 'Vexor Navy Issue': 17843, 'Vindicator': 17740, 'Widow': 22436, 'Worm': 17930 };
  var REND = {}, RQ = [], rBusy = false;
  function rend(nm, sz) {
    var id = TYPEID[nm]; if (!id) return null;
    var r = REND[nm]; if (r) return r;
    r = REND[nm] = { c: null, dark: null, fail: false };
    var im = new Image(); im.crossOrigin = 'anonymous';
    im.onload = function () { RQ.push([r, im]); rendPump(); };
    im.onerror = function () { r.fail = true; };
    im.src = 'https://images.evetech.net/types/' + id + '/render?size=' + (sz || 256);
    return r;
  }
  function rendPump() { // one cut-out at a time, between frames
    if (rBusy || !RQ.length) return; rBusy = true;
    setTimeout(function () { var j = RQ.shift(); try { cutRender(j[0], j[1]); } catch (e) { j[0].fail = true; } rBusy = false; rendPump(); }, 16);
  }
  function cutRender(r, im) {
    var S = Math.min(256, im.naturalWidth || 256), cv = document.createElement('canvas'); cv.width = cv.height = S;
    var g = cv.getContext('2d', { willReadFrequently: true }); g.drawImage(im, 0, 0, S, S);
    var id = g.getImageData(0, 0, S, S), d = id.data, N = S * S, i, j, x, y, k, m, v;
    function df(a, b) { return Math.abs(d[a * 4] - d[b * 4]) + Math.abs(d[a * 4 + 1] - d[b * 4 + 1]) + Math.abs(d[a * 4 + 2] - d[b * 4 + 2]); }
    var G = new Float32Array(N), NB = [1, -1, S, -S, S + 1, S - 1, 1 - S, -S - 1];
    for (y = 1; y < S - 1; y++) for (x = 1; x < S - 1; x++) { i = y * S + x; m = 0; for (k = 0; k < 8; k++) { v = df(i, i + NB[k]); if (v > m) m = v; } G[i] = m; }
    // the nebula: flood in from the edges through smooth pixels
    var bg = new Uint8Array(N), q = new Int32Array(N), qh = 0, qt = 0, DX = [1, -1, 0, 0], DY = [0, 0, 1, -1];
    function seed(b) { if (!bg[b]) { bg[b] = 1; q[qt++] = b; } }
    for (k = 0; k < S; k++) { seed(k); seed((S - 1) * S + k); seed(k * S); seed(k * S + S - 1); }
    while (qh < qt) { i = q[qh++]; x = i % S; y = (i / S) | 0;
      for (k = 0; k < 4; k++) { var xx = x + DX[k], yy = y + DY[k]; if (xx < 0 || yy < 0 || xx >= S || yy >= S) continue; j = yy * S + xx;
        if (!bg[j] && G[j] < 36 && df(i, j) < 24) { bg[j] = 1; q[qt++] = j; } } }
    // a smooth model of the nebula (a coarse grid, gaps filled from their neighbours)
    var B = 16, gs = S / B, acc = new Float32Array(B * B * 4);
    for (i = 0; i < N; i++) if (bg[i]) { k = ((((i / S) | 0) / gs) | 0) * B + (((i % S) / gs) | 0); acc[k * 4] += d[i * 4]; acc[k * 4 + 1] += d[i * 4 + 1]; acc[k * 4 + 2] += d[i * 4 + 2]; acc[k * 4 + 3]++; }
    for (var it = 0; it < 20; it++) for (k = 0; k < B * B; k++) if (acc[k * 4 + 3] < 4) {
      var kx = k % B, ky = (k / B) | 0, sr = 0, sg = 0, sb = 0, n = 0;
      for (var e = 0; e < 4; e++) { var ax = kx + DX[e], ay = ky + DY[e]; if (ax < 0 || ay < 0 || ax >= B || ay >= B) continue; m = ay * B + ax;
        if (acc[m * 4 + 3] >= 4) { sr += acc[m * 4] / acc[m * 4 + 3]; sg += acc[m * 4 + 1] / acc[m * 4 + 3]; sb += acc[m * 4 + 2] / acc[m * 4 + 3]; n++; } }
      if (n) { acc[k * 4] = sr / n * 4; acc[k * 4 + 1] = sg / n * 4; acc[k * 4 + 2] = sb / n * 4; acc[k * 4 + 3] = 4; } }
    function bgc(px, py, ch) {
      var fx = Math.min(B - 1.001, Math.max(0, px / gs - .5)), fy = Math.min(B - 1.001, Math.max(0, py / gs - .5)), x0 = fx | 0, y0 = fy | 0, u = fx - x0, w = fy - y0;
      function at(a, b) { var mm = b * B + a; return acc[mm * 4 + 3] ? acc[mm * 4 + ch] / acc[mm * 4 + 3] : 0; }
      return at(x0, y0) * (1 - u) * (1 - w) + at(x0 + 1, y0) * u * (1 - w) + at(x0, y0 + 1) * (1 - u) * w + at(x0 + 1, y0 + 1) * u * w;
    }
    // how far each remaining pixel is from the nebula behind it -> alpha, softened at the edges
    var A = new Float32Array(N), A2 = new Float32Array(N);
    for (i = 0; i < N; i++) { if (bg[i]) continue; x = i % S; y = (i / S) | 0;
      v = Math.abs(d[i * 4] - bgc(x, y, 0)) + Math.abs(d[i * 4 + 1] - bgc(x, y, 1)) + Math.abs(d[i * 4 + 2] - bgc(x, y, 2));
      A[i] = Math.min(1, v / 60); if (G[i] > 40) A[i] = Math.max(A[i], .85); }
    for (y = 1; y < S - 1; y++) for (x = 1; x < S - 1; x++) { i = y * S + x; A2[i] = (A[i] * 4 + A[i - 1] + A[i + 1] + A[i - S] + A[i + S]) / 8; }
    // keep the big connected parts (the hull and its big pieces), drop specks of nebula
    var lab = new Int32Array(N).fill(-1), sizes = [];
    for (var s0 = 0; s0 < N; s0++) { if (lab[s0] >= 0 || A2[s0] < .275) continue; var cl = sizes.length, cnt = 0; qh = 0; qt = 0; q[qt++] = s0; lab[s0] = cl;
      while (qh < qt) { i = q[qh++]; cnt++; x = i % S; y = (i / S) | 0;
        for (var oy = -1; oy <= 1; oy++) for (var ox = -1; ox <= 1; ox++) { var x2 = x + ox, y2 = y + oy; if (x2 < 0 || y2 < 0 || x2 >= S || y2 >= S) continue; j = y2 * S + x2; if (lab[j] < 0 && A2[j] >= .275) { lab[j] = cl; q[qt++] = j; } } }
      sizes.push(cnt); }
    var big = 1; for (k = 0; k < sizes.length; k++) if (sizes[k] > big) big = sizes[k];
    function kept(c) { return c >= 0 && sizes[c] >= big * .06; }
    var X0 = S, Y0 = S, X1 = -1, Y1 = -1, AF = new Float32Array(N);
    for (i = 0; i < N; i++) { var al = A2[i]; x = i % S; y = (i / S) | 0;
      if (al > 0) { var ok = kept(lab[i]);
        if (!ok && lab[i] < 0) for (var py = -2; py <= 2 && !ok; py++) for (var px2 = -2; px2 <= 2 && !ok; px2++) { var x3 = x + px2, y3 = y + py; if (x3 >= 0 && y3 >= 0 && x3 < S && y3 < S && kept(lab[y3 * S + x3])) ok = true; }
        if (!ok) al = 0; }
      if (al > 0 && al < 1) for (k = 0; k < 3; k++) d[i * 4 + k] = Math.max(0, Math.min(255, (d[i * 4 + k] - bgc(x, y, k) * (1 - al)) / Math.max(al, .55)));
      AF[i] = al;
      if (al > .25) { if (x < X0) X0 = x; if (x > X1) X1 = x; if (y < Y0) Y0 = y; if (y > Y1) Y1 = y; } }
    if (X1 < X0) { r.fail = true; return; }
    for (y = 0; y < S; y++) for (x = 0; x < S; x++) { i = y * S + x; var mn = AF[i]; // pull the edge in by half a pixel: no light rim of nebula round the hull
      if (x > 0) mn = Math.min(mn, AF[i - 1]); if (x < S - 1) mn = Math.min(mn, AF[i + 1]); if (y > 0) mn = Math.min(mn, AF[i - S]); if (y < S - 1) mn = Math.min(mn, AF[i + S]);
      d[i * 4 + 3] = Math.round((AF[i] * .45 + mn * .55) * 255); }
    g.putImageData(id, 0, 0);
    var o = document.createElement('canvas'); o.width = X1 - X0 + 1; o.height = Y1 - Y0 + 1; o.getContext('2d').drawImage(cv, X0, Y0, o.width, o.height, 0, 0, o.width, o.height);
    var dk = document.createElement('canvas'); dk.width = o.width; dk.height = o.height; var dg = dk.getContext('2d'); dg.drawImage(o, 0, 0);
    var dd = dg.getImageData(0, 0, dk.width, dk.height); // burnt: the colour drained out, the metal gone dark grey-brown
    for (i = 0; i < dd.data.length; i += 4) { var lu = dd.data[i] * .3 + dd.data[i + 1] * .59 + dd.data[i + 2] * .11; dd.data[i] = lu * .42 + dd.data[i] * .08; dd.data[i + 1] = lu * .38 + dd.data[i + 1] * .06; dd.data[i + 2] = lu * .35 + dd.data[i + 2] * .05; }
    dg.putImageData(dd, 0, 0);
    r.c = o; r.dark = dk;
  }
  var FXS = {};
  function fxSheet(k, fw, fh, cols, n) { // a sprite sheet of one in-game effect, frames left to right, top to bottom
    var o = FXS[k]; if (o) return o;
    o = FXS[k] = { im: new Image(), fw: fw, fh: fh, cols: cols, n: n, ok: false };
    var im = new Image();
    im.onload = function () { // the sheets are light on black: give each pixel an alpha from its brightness, so it adds as light on the clear battle layer
      try {
        var c = document.createElement('canvas'); c.width = im.naturalWidth; c.height = im.naturalHeight; var g = c.getContext('2d', { willReadFrequently: true });
        g.drawImage(im, 0, 0); var id = g.getImageData(0, 0, c.width, c.height), d = id.data;
        for (var i = 0; i < d.length; i += 4) { var m = Math.max(d[i], d[i + 1], d[i + 2]); if (m) { d[i] = d[i] * 255 / m; d[i + 1] = d[i + 1] * 255 / m; d[i + 2] = d[i + 2] * 255 / m; } d[i + 3] = m; }
        g.putImageData(id, 0, 0); o.im = c; o.ok = true;
      } catch (e) { o.ok = false; }
    };
    im.src = APPBASE + 'fx/' + k + '.webp';
    return o;
  }
  // Motion stops for the system "reduce motion" setting, or when the visitor presses the pause button (WCAG 2.2.2)
  var mq = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
  var reduce = (mq && mq.matches) || document.documentElement.classList.contains('rm');
  function compact(n) {
    var a = Math.abs(n), u = [[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']];
    for (var i = 0; i < u.length; i++) if (a >= u[i][0]) return (n / u[i][0]).toFixed(2).replace(/\.?0+$/, '') + u[i][1];
    return String(Math.round(n));
  }

  var skin = document.body.getAttribute('data-skin') || 'photon';
  if (skin === 'cinematic') {
    var onScroll = function () { document.body.classList.toggle('scrolled', (window.scrollY || 0) > 20); };
    window.addEventListener('scroll', onScroll, { passive: true }); onScroll();
  }
  /* --- backdrop: an official EVE Online screenshot per theme, slowly drifting, with live light on top ---
     The art is CCP's own (EVE Universe site, served from its CDN). The canvas above it only adds light:
     thrusters that flicker where the ships' engines are in the picture, a sun that flares, and one effect
     per faction. Coordinates below are fractions of each picture (x, y from the top left). */
  function scene() {
    var gen = window.__essScene = (window.__essScene || 0) + 1; // a newer scene (theme preview) retires this one
    var CF = 'https://images.ctfassets.net/1gqwxa4vbed9/';
    var ART = {
      amarr: {
        src: CF + '4LmNwfsCoxiHDvb7W0grAr/b1d58bd4d581199e12cf66e6086337b5/Amarr_screenshot.png', w: 2400, h: 1473, focus: [.56, .42],
        sun: [.975, .73, '255,214,150', 1.3], glow: [[.25, .04, '255,200,120', .5]],
        engines: [[.576, .093, 1], [.608, .161, 1], [.703, .331, .9], [.152, .306, .8], [.19, .403, .8], [.358, .196, .6], [.757, .719, .5], [.77, .775, .5]],
        engine: '150,205,255', sparks: [[.22, .78], [.45, .79], [.40, .825]], fx: 'amarr',
        /* Amarr: lasers. Beam batteries on the big hull and the Apocalypse, pulse lasers on the escorts, and Praetor-style
           laser drones out of the big hull. The lasers sit on the enemy's shields, then burn glowing spots into the armour.
           Minmatar autocannons answer, bursting on Amarr armour; the armour repairers answer in gold nanite light, and a
           Guardian-style remote armour beam keeps the left-hand escorts up. */
        battle: function () {
          var big = [[.60, .22], [.63, .30], [.67, .40], [.72, .50], [.78, .58], [.85, .45]], left = [[.24, .28], [.27, .40], [.22, .52]];
          var foe = [[.22, .78], [.40, .825], [.45, .79], [.30, .90], [.06, .86], [.52, .93]];
          return { foe: foe, foeShips: true, tank: 'armor', foeShield: '255,214,170', foeEngine: '255,170,110',
            reps: { kind: 'armor', col: '255,205,120', at: [[.60, .22, 1.3], [.67, .40, 1.5], [.78, .58, 1.3], [.85, .45, 1], [.24, .28, .9], [.27, .40, .9], [.22, .52, .9]] },
            groups: [
            { w: 'beam', from: big, to: foe, gap: [450, 1300], col: '255,150,70', core: '255,244,222', width: 2.6, dur: [1100, 1700] },
            { w: 'beam', from: left, to: foe, gap: [800, 1800], col: '255,120,60', core: '255,236,210', width: 2.2, dur: [900, 1500] },
            { w: 'pulse', from: [[.36, .20], [.757, .719], [.77, .775]], to: foe, gap: [700, 1500], col: '255,80,95', core: '255,225,225', width: 1.7 },
            { w: 'drones', bay: [[.67, .40], [.72, .50]], n: 5, r: .035, gun: 'laser', rof: [450, 1000], col: '255,170,90', core: '255,240,215' },
            { w: 'rep', from: [[.63, .30], [.72, .50]], to: left, fixed: true, kind: 'armor', gap: [3200, 5200], col: '255,190,90', core: '255,245,220', plus: '255,215,140', dur: [3000, 4500] },
            { w: 'auto', from: foe, to: big.concat(left), gap: [1000, 2400], col: '255,196,120', hit: true }
          ] };
        }
      },
      caldari: {
        src: CF + '7aPmSbbrTTcEhzcO5vCjmV/ecf4f89669ed05f1a1744fb7a0ec515f/Caldari_screenshot.png', w: 2400, h: 1473, focus: [.42, .4],
        sun: [.278, .268, '190,225,255', 1.1],
        engines: [[.424, .424, 1], [.386, .368, .8], [.475, .6, 1], [.623, .63, 1], [.728, .822, .9], [.873, .698, .5]],
        engine: '170,215,255', trail: [-.857, .515], fx: 'caldari',
        /* Caldari: missile volleys and railguns, and Hornet-style drones firing small kinetic slugs. Missiles burst on the
           enemy's shields, slugs knock chips off its armour once they fall. Gallente blasters answer, splashing on Caldari
           shields; the shield boosters pulse on the hit hull, and a Basilisk-style remote shield beam links the fleet. */
        battle: function () {
          var big = [[.48, .36], [.52, .47], [.58, .56], [.68, .62], [.80, .66], [.88, .55]];
          var launch = [[.40, .25], [.38, .32], [.63, .62], [.73, .80], [.52, .47]];
          var foe = [[.12, .42], [.06, .25], [.20, .60], [.03, .62], [.30, .86], [.15, .75]];
          return { foe: foe, tank: 'shield', shield: '120,200,255', foeShield: '150,235,205', foeEngine: '150,230,255',
            reps: { kind: 'shield', col: '130,205,255', at: [[.48, .36, 1.3], [.52, .47, 1.5], [.58, .56, 1.3], [.68, .62, 1.2], [.80, .66, 1.1], [.40, .25, .9], [.73, .80, 1]] },
            groups: [
            { w: 'missile', warhead: 'scourge', from: launch, to: foe, gap: [900, 1800], volley: 4, col: '255,226,170', smoke: '190,200,210' },
            { w: 'rail', from: big, to: foe, gap: [450, 1200], col: '140,205,255', core: '235,248,255' },
            { w: 'drones', bay: [[.52, .47], [.58, .56]], n: 5, r: .03, gun: 'rail', rof: [550, 1100], col: '150,210,255', core: '235,248,255' },
            { w: 'rep', from: [[.52, .47]], to: [[.40, .25], [.68, .62], [.73, .80]], fixed: true, kind: 'shield', gap: [3400, 5600], col: '120,190,255', core: '230,245,255', plus: '190,230,255', dur: [3000, 4500] },
            { w: 'bolt', from: foe, to: big.concat(launch), gap: [600, 1400], col: '120,255,170', core: '235,255,240', hit: true }
          ] };
        }
      },
      gallente: {
        src: CF + '6CuLAtqZujP9vXcYKfMB4W/f01ee84a0e912bd1d2216539cc192262/Gallente_screenshot.png', w: 2400, h: 1279, focus: [.4, .45],
        sun: [.47, .56, '150,240,210', .8],
        engines: [[.228, .464, 1], [.342, .19, .8], [.592, .167, .8], [.658, .564, .9], [.829, .638, .9], [.81, .393, .6]],
        engine: '120,205,255', lights: [.02, .0, .72, .85], fx: 'gallente',
        /* Gallente: blasters up close, railguns from the big hull, and Ogre-style heavy drones that spray plasma of their
           own. Blaster hits splash green on the enemy. Minmatar autocannons answer, bursting on Gallente armour; the
           armour repairers sparkle green, and an Oneiros-style remote armour beam runs between the ships. */
        battle: function () {
          var ships = [[.83, .64], [.81, .39], [.70, .57], [.60, .29], [.66, .56]];
          var foe = [[.93, .50], [.90, .27], [.95, .74], [.88, .86]];
          return { foe: foe, tank: 'armor', foeShield: '255,214,170', foeEngine: '255,170,110',
            reps: { kind: 'armor', col: '170,255,200', at: [[.83, .64, 1.2], [.81, .39, 1.1], [.70, .57, 1.3], [.60, .29, 1.2], [.66, .56, 1.1]] },
            groups: [
            { w: 'bolt', from: ships, to: foe, gap: [350, 900], col: '90,255,170', core: '230,255,240', burst: 4 },
            { w: 'rail', from: [[.58, .28], [.50, .33], [.40, .38]], to: foe, gap: [900, 1900], col: '130,200,255', core: '235,248,255' },
            { w: 'drones', bay: [[.70, .57], [.66, .56]], n: 8, r: .045, gun: 'bolt', rof: [500, 1000], col: '120,255,190', core: '235,255,245' },
            { w: 'drones', bay: [[.81, .39]], n: 5, r: .035, gun: 'bolt', rof: [600, 1200], col: '140,255,200', core: '235,255,245' },
            { w: 'rep', from: [[.60, .29]], to: [[.81, .39], [.70, .57]], fixed: true, kind: 'armor', gap: [3400, 5600], col: '130,255,180', core: '235,255,240', plus: '190,255,210', dur: [3000, 4500] },
            { w: 'auto', from: foe, to: ships, gap: [900, 2000], col: '255,190,120', hit: true }
          ] };
        }
      },
      minmatar: {
        src: CF + '5ovcLxWOGvnOWrj5a03L2D/80f3e512ddafebafe04722461fcea849/Minmatar_screenshot.png', w: 2400, h: 1473, focus: [.32, .45],
        sun: [.12, .12, '255,214,170', 1.2],
        engines: [[.218, .12, .9], [.19, .362, 1], [.133, .671, .9], [.367, .62, 1], [.561, .145, .8], [.595, .3, .9], [.475, .595, .8], [.304, .651, .7]],
        engine: '255,165,85', guns: [.6, .8], fx: 'minmatar',
        /* Minmatar: artillery broadsides, autocannon bursts and rockets, and Warrior-style drones chattering autocannons.
           Shells and bursts throw flame and shrapnel off the enemy. Amarr lasers answer on Minmatar shields; the shield
           boosters pulse on the hit hull, and a Scimitar-style remote shield beam backs up the line. */
        battle: function () {
          var hull = [[.25, .25], [.30, .38], [.22, .50], [.36, .58], [.42, .45], [.47, .60], [.62, .28], [.58, .35], [.20, .15]];
          var foe = [[.72, .97], [.62, .99], [.86, .86], [.95, .62], [.80, .75]];
          return { foe: foe, tank: 'shield', shield: '200,220,255', foeShield: '255,214,160', foeEngine: '255,200,140',
            reps: { kind: 'shield', col: '190,215,255', at: [[.25, .25, 1.2], [.30, .38, 1.3], [.22, .50, 1.2], [.36, .58, 1.2], [.42, .45, 1.1], [.47, .60, 1.1], [.62, .28, 1]] },
            groups: [
            { w: 'shell', from: hull, to: foe, gap: [350, 1000], col: '255,190,110' },
            { w: 'auto', from: [[.47, .60], [.36, .58], [.58, .35], [.42, .45]], to: foe, gap: [500, 1300], col: '255,200,120' },
            { w: 'missile', warhead: 'nova', from: [[.62, .28], [.42, .45]], to: foe, gap: [1600, 2800], volley: 3, col: '255,200,140', smoke: '160,140,130', small: true },
            { w: 'drones', bay: [[.42, .45], [.47, .60]], n: 6, r: .04, gun: 'auto', rof: [500, 1000], col: '255,190,110' },
            { w: 'rep', from: [[.47, .60]], to: [[.36, .58], [.30, .38]], fixed: true, kind: 'shield', gap: [3600, 6000], col: '190,215,255', core: '240,245,255', plus: '220,235,255', dur: [3000, 4500] },
            { w: 'beam', from: foe, to: hull, gap: [1400, 2800], col: '255,120,60', core: '255,236,210', width: 1.8, dur: [700, 1100], hit: true }
          ] };
        }
      },
      guristas: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/3yN8YdusVXg0BHMmPWrmeb/d210073a58b63a9cd7e289f89edfd4ba/guristas_battlecruiser_01.png', w: 3840, h: 2160, focus: [.5, .42],
        sun: [.52, .06, '255,214,140', .9],
        engines: [[.688, .445, 1], [.682, .5, .9], [.322, .128, .7], [.362, .367, .5], [.519, .655, .5]], engine: '255,200,110',
        fires: [[.362, .367], [.519, .655]], beacon: [.73, .12], fx: 'guristas',
        /* Guristas: missile volleys from the Alligator, the base's railguns, and drones firing kinetic slugs. Return blaster
           fire splashes on the yellow Guristas shields, and the shield boosters on the Alligator and the base pulse back. */
        battle: function () {
          var gator = [[.48, .33], [.55, .32], [.60, .36], [.52, .40]], base = [[.85, .45], [.92, .42], [.75, .62], [.97, .55]];
          var foe = [[.12, .30], [.05, .15], [.30, .22], [.20, .42], [.38, .12]];
          return { salvage: { p: .7 }, foe: foe, tank: 'shield', shield: '255,214,120', foeShield: '160,205,255', foeEngine: '150,200,255',
            reps: { kind: 'shield', col: '255,214,120', at: [[.52, .36, 1.5], [.60, .36, 1.2], [.85, .45, 1.4], [.92, .42, 1.2], [.75, .62, 1.2]] },
            groups: [
            { w: 'missile', warhead: 'scourge', from: gator, to: foe, gap: [800, 1600], volley: 5, col: '255,214,120', smoke: '190,180,160' },
            { w: 'rail', from: base, to: foe, gap: [700, 1500], col: '255,226,140', core: '255,250,230' },
            { w: 'drones', bay: [[.52, .40], [.55, .32]], n: 7, r: .04, gun: 'rail', rof: [500, 1100], col: '255,214,100', core: '255,250,225' },
            { w: 'bolt', from: foe, to: gator.concat(base), gap: [700, 1500], col: '255,110,80', hit: true }
          ] };
        }
      },
      angel: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/2GruLHtu4hkrWRjpI0IuxD/68f3f98051f661bb18ad9761d39fb251/angel_battlecruiser_01.png', w: 3840, h: 2160, focus: [.42, .45],
        sun: [.64, .14, '255,176,96', 1.1], glow: [[.12, .1, '255,150,70', .45]],
        engines: [[.512, .498, 1], [.516, .52, 1], [.513, .548, .9], [.461, .705, .6], [.428, .30, .7], [.37, .255, .5], [.847, .404, .6]],
        engine: '255,196,120', navs: [[.05, .67], [.18, .72]], flak: [.55, .05, .98, .45], mwd: [0, 1, 2], fx: 'angel',
        /* Angel Cartel: the battlecruiser and its escorts fly left, autocannons chattering and artillery booming, the
           station's guns joining in; projectile drones out of the battlecruiser; a webifier slows the enemy. Hybrid fire
           answers on the Angel shields, and the shield boosters pulse back. */
        battle: function () {
          var hull = [[.30, .55], [.36, .585], [.42, .61], [.26, .60], [.47, .52]], esc = [[.33, .235], [.40, .27], [.82, .41], [.87, .43]], base = [[.62, .18], [.74, .20], [.90, .14]];
          var foe = [[.04, .40], [.10, .88], [.22, .93], [.03, .18], [.55, .93]];
          return { salvage: { p: .7 }, foe: foe, tank: 'shield', shield: '255,215,170', foeShield: '160,205,255', foeEngine: '150,210,255',
            reps: { kind: 'shield', col: '255,210,160', at: [[.36, .585, 1.4], [.30, .55, 1.2], [.42, .61, 1.3], [.40, .27, 1], [.82, .41, 1], [.74, .20, 1.2]] },
            groups: [
            { w: 'auto', from: hull.concat(esc), to: foe, gap: [300, 800], col: '255,206,130' },
            { w: 'shell', from: hull.concat(base), to: foe, gap: [500, 1300], col: '255,180,100' },
            { w: 'auto', from: esc, to: foe, gap: [700, 1500], col: '255,190,110' },
            { w: 'web', from: hull, to: foe, gap: [3200, 5200], col: '205,160,255', dur: [2600, 4000] },
            { w: 'drones', bay: [[.36, .585], [.42, .61]], n: 6, r: .04, gun: 'auto', rof: [450, 950], col: '255,190,110' },
            { w: 'bolt', from: foe, to: hull.concat(esc), gap: [900, 1900], col: '150,210,255', core: '235,248,255', hit: true }
          ] };
        }
      },
      bloodraiders: {
        src: CF + '6TssSek17Gt0iCOzIbmxss/51cb51f845d0faf63156d8e5c350d0a0/Blood_Raiders_screenshot.png', w: 2500, h: 1394, focus: [.45, .5],
        sun: [.224, .524, '255,150,95', 1.3],
        engines: [[.392, .692, 1], [.423, .762, 1], [.532, .787, .9], [.409, .716, .7], [.403, .66, .6], [.171, .308, .8], [.126, .509, .8], [.258, .607, .6],
                  [.437, .406, .9], [.452, .42, .8], [.79, .46, .7], [.86, .45, .6], [.355, .797, .5]],
        engine: '160,205,255', maw: [.62, .62], fx: 'bloodraiders',
        /* Blood Raider Covenant against the Amarr Navy, heading right. The Bhaalgorn fires beam lasers from the turret
           barrels at its bow (where the muzzle glow is in the picture), with an energy neutraliser and a webifier on its
           target; the three Ashimmu cruisers (the upright crescents) fire pulse lasers and drain their targets with
           nosferatu, the stolen energy feeding their own armour repairers; Cruor frigates web; blood-red light drones go
           out. The Amarr Navy (Apocalypse and Omen Navy Issues, Imperial Navy Slicers, an Augoror Navy Issue repairing
           them) comes in from the right and burns into Covenant armour with lasers. */
        battle: function () {
          var bhaal = [[.742, .648], [.763, .659], [.792, .657], [.80, .665], [.763, .765], [.757, .78]];
          var ash = [[.215, .20], [.22, .28], [.215, .36], [.455, .33], [.46, .42], [.455, .50], [.225, .52], [.225, .60], [.225, .68]];
          var cruor = [[.43, .415], [.25, .62], [.36, .80]];
          return { space: [[.86, .1, 1, .95], [.5, .05, 1, .45], [.5, .82, 1, 1]], foe: [], foeSide: .9, margin: 4, tank: 'armor', foeShield: '255,214,160', foeEngine: '255,200,120',
            own: [[.62, .62], [.70, .60], [.55, .66], [.18, .27], [.42, .40], [.20, .58], [.43, .415]],
            foes: [
              { name: 'Apocalypse Navy Issue', who: 'Amarr Navy', race: 'amarr', cls: 'bs', w: 'beam', col: '255,190,90', core: '255,245,220', width: 2.2, dur: [1000, 1500], gap: [2200, 3600] },
              { name: 'Omen Navy Issue', who: 'Amarr Navy', race: 'amarr', cls: 'cruiser', w: 'pulse', col: '255,150,80', core: '255,235,210', width: 1.4, gap: [1500, 2600] },
              { name: 'Imperial Navy Slicer', who: 'Amarr Navy', race: 'amarr', cls: 'frigate', w: 'pulse', col: '255,170,90', core: '255,240,215', width: 1, gap: [1200, 2200] },
              { name: 'Augoror Navy Issue', who: 'Amarr Navy', race: 'amarr', cls: 'cruiser', logi: 'armor', col: '255,200,110', plus: '255,225,160' }
            ],
            tags: [{ p: [.64, .58], name: 'Bhaalgorn', who: 'Blood Raider Covenant', r: 50 }, { p: [.43, .40], name: 'Ashimmu', who: 'Blood Raider Covenant', r: 30 }],
            reps: { kind: 'armor', col: '255,120,90', at: [[.62, .62, 1.6], [.72, .60, 1.4], [.18, .27, 1.1], [.43, .42, 1.2], [.20, .60, 1.1]] },
            groups: [
            { w: 'beam', from: bhaal, gap: [500, 1200], col: '255,60,50', core: '255,220,210', width: 2.4, dur: [1000, 1600] },
            { w: 'pulse', from: ash, gap: [700, 1500], col: '255,50,70', core: '255,215,220', width: 1.5 },
            { w: 'neut', from: [[.70, .60], [.62, .58]], gap: [2400, 4000], col: '230,40,50', core: '255,160,150', dur: [2200, 3200], feed: true },
            { w: 'neut', from: ash, gap: [2000, 3400], col: '255,60,90', core: '255,170,170', dur: [1800, 2600], feed: true },
            { w: 'web', from: [[.70, .62]].concat(cruor), gap: [3000, 5000], col: '255,110,110', dur: [2500, 4000] },
            { w: 'drones', bay: [[.62, .70], [.55, .68]], n: 5, r: .035, gun: 'laser', rof: [450, 1000], col: '255,70,60', core: '255,215,205' }
          ] };
        }
      },
      sansha: {
        src: CF + '5PFZ3v5rb3HYA0RcZjLJAD/2729b49176eab8864583adab3bf8557c/sansha_screenshot.png', w: 2500, h: 1210, focus: [.42, .5],
        sun: [.616, .442, '170,235,255', 1.2],
        engines: [[.248, .763, .6], [.334, .794, .6], [.389, .73, .6], [.551, .71, .5], [.627, .763, .4], [.70, .635, .5]],
        engine: '160,240,215', lamps: [[.241, .321], [.31, .428], [.50, .47]], core: [.43, .45], fx: 'sansha',
        /* Sansha's Nation, an Incursion. The Revenant is a supercarrier and has no guns: it launches fighters from its
           lit bays, two squadrons of light fighters dogfighting and a squadron of Shadow heavy fighters making bombing
           runs. The Succubus frigates (bottom left) fire pulse lasers, jam with ECM and hold targets with warp
           disruptors. The capsuleer Incursion fleet (Vindicators, Machariels, Leshaks, Paladins, with Nestor and
           Guardian logistics repairing each other) comes in from the left and fires on Sansha armour. */
        battle: function () {
          var tubes = [[.495, .452], [.508, .458], [.526, .548], [.533, .556], [.545, .45]], succ = [[.36, .70], [.38, .725], [.31, .745], [.25, .695]];
          return { space: [[0, 0, .6, .28], [0, .28, .17, 1], [0, .75, .6, 1]], foe: [], foeSide: .15, margin: 5, tank: 'armor', foeShield: '170,205,255', foeEngine: '255,190,130',
            own: [[.40, .45], [.30, .38], [.55, .55], [.36, .70], [.31, .745]],
            foes: [
              { name: 'Vindicator', who: 'Incursion fleet', race: 'serpentis', cls: 'bs', w: 'bolt', col: '170,255,90', core: '245,255,225', burst: 4, gap: [1400, 2400] },
              { name: 'Machariel', who: 'Incursion fleet', race: 'minmatar', cls: 'bs', w: 'auto', col: '255,200,120', gap: [1200, 2200] },
              { name: 'Leshak', who: 'Incursion fleet', race: 'trig', cls: 'bs', w: 'ramp', col: '255,80,50', core: '255,230,200', width: 1.4, dur: [2400, 3600], gap: [3000, 4500] },
              { name: 'Paladin', who: 'Incursion fleet', race: 'amarr', cls: 'bs', w: 'beam', col: '255,190,90', core: '255,245,220', width: 2, dur: [1000, 1500], gap: [2000, 3200] },
              { name: 'Nestor', who: 'Incursion fleet logistics', race: 'gallente', cls: 'bs', logi: 'armor', col: '255,140,140', plus: '255,220,220' },
              { name: 'Guardian', who: 'Incursion fleet logistics', race: 'amarr', cls: 'cruiser', logi: 'armor', col: '255,200,110', plus: '255,225,160' }
            ],
            tags: [{ p: [.40, .40], name: 'Revenant', who: "Sansha's Nation supercarrier", r: 50 }, { p: [.36, .70], name: 'Succubus', who: "Sansha's Nation", r: 14 }],
            reps: { kind: 'armor', col: '150,255,170', at: [[.40, .45, 2], [.30, .38, 1.6], [.55, .55, 1.6], [.36, .70, .9], [.31, .745, .9]] },
            groups: [
            { w: 'drones', fighter: true, glyph: { race: 'sansha', cls: 'fighter', name: 'Light fighters', who: 'Revenant' }, bay: tubes, n: 6, r: .05, gun: 'laser', rof: [500, 1000], col: '150,255,140', core: '240,255,230' },
            { w: 'drones', fighter: true, glyph: { race: 'sansha', cls: 'fighter', name: 'Shadow', who: 'Heavy fighters, Revenant' }, bay: tubes, n: 3, r: .04, gun: 'bomb', rof: [2600, 4000], dmg: .06, bombCol: '170,255,150', col: '170,255,160', core: '240,255,230' },
            { w: 'drones', fighter: true, glyph: { race: 'sansha', cls: 'fighter', name: 'Light fighters', who: 'Revenant' }, bay: tubes, n: 6, r: .05, gun: 'laser', rof: [500, 1000], col: '150,255,140', core: '240,255,230' },
            { w: 'pulse', from: succ, gap: [700, 1500], col: '170,255,120', core: '240,255,225', width: 1.4 },
            { w: 'ecm', from: succ, gap: [3000, 5000] },
            { w: 'point', from: succ, gap: [3200, 5200], col: '120,255,150', dur: [3000, 4500] }
          ] };
        }
      },
      serpentis: {
        src: CF + '5XW1CGKwKWTZj6rhi5NjCO/040f39d49714fa6a282cddeaffab7d39/Serpentis_screenshot.png', w: 2500, h: 1416, focus: [.48, .45],
        sun: [.27, .43, '205,235,255', 1.0],
        engines: [[.585, .639, 1], [.608, .657, 1], [.631, .668, .9], [.646, .695, .9], [.69, .448, .7], [.71, .445, .6], [.15, .37, .8], [.17, .385, .7], [.272, .431, .9]],
        engine: '140,230,255', greens: [[.24, .122], [.28, .096], [.345, .143], [.41, .163], [.158, .323], [.72, .55], [.66, .6], [.77, .6]], fx: 'serpentis',
        /* Serpentis against the Federation Navy, heading right. The Vendetta supercarrier (top left) launches fighters
           and remote-repairs the Vindicator; the Vindicator (right) fires blasters from its forward hardpoints and webs its
           target (it is web-bonused); the Daredevil frigates close in with blasters and dampen enemy sensors (Serpentis'
           EWAR of choice); light drones spray plasma. The Federation Navy (Megathron and Vexor Navy Issues, Federation Navy
           Comets, an Exequror Navy Issue repairing them) answers with railguns and blasters on Serpentis armour. */
        battle: function () {
          var vin = [[.80, .585], [.79, .62], [.82, .64], [.77, .66], [.70, .55], [.74, .54]], dare = [[.51, .45], [.44, .60], [.735, .445], [.36, .80], [.40, .76]];
          return { salvage: { p: .7 }, space: [[.85, .1, 1, .95], [.5, .05, 1, .42], [.45, .82, 1, 1]], foe: [], foeSide: .9, margin: 4, tank: 'armor', foeShield: '170,225,190', foeEngine: '120,255,200',
            own: [[.70, .62], [.78, .64], [.30, .25], [.40, .30], [.51, .45], [.40, .78]],
            foes: [
              { name: 'Megathron Navy Issue', who: 'Federation Navy', race: 'gallente', cls: 'bs', w: 'rail', col: '130,200,255', core: '235,248,255', gap: [1600, 2800] },
              { name: 'Vexor Navy Issue', who: 'Federation Navy', race: 'gallente', cls: 'cruiser', w: 'bolt', col: '120,255,190', core: '235,255,245', burst: 3, gap: [1400, 2400] },
              { name: 'Federation Navy Comet', who: 'Federation Navy', race: 'gallente', cls: 'frigate', w: 'bolt', col: '120,255,170', core: '235,255,240', burst: 2, gap: [1100, 2000] },
              { name: 'Exequror Navy Issue', who: 'Federation Navy', race: 'gallente', cls: 'cruiser', logi: 'armor', col: '130,255,180', plus: '190,255,210' }
            ],
            tags: [{ p: [.77, .55], name: 'Vindicator', who: 'Serpentis', r: 40 }, { p: [.44, .20], name: 'Vendetta', who: 'Serpentis supercarrier', r: 60 }],
            reps: { kind: 'armor', col: '190,255,150', at: [[.72, .62, 1.6], [.80, .58, 1.3], [.30, .25, 2], [.51, .45, .9], [.44, .60, .9]] },
            groups: [
            { w: 'bolt', from: vin, gap: [300, 800], col: '170,255,90', core: '245,255,225', burst: 4 },
            { w: 'web', from: [[.80, .585], [.82, .64]], gap: [2800, 4600], col: '190,255,120', dur: [2600, 4000] },
            { w: 'bolt', from: dare, gap: [600, 1300], col: '190,255,110', core: '245,255,230', burst: 3 },
            { w: 'drones', fighter: true, glyph: { race: 'serpentis', cls: 'fighter', name: 'Fighters', who: 'Vendetta' }, bay: [[.28, .43], [.22, .40]], n: 6, r: .05, gun: 'bolt', rof: [600, 1100], col: '190,255,140', core: '245,255,230' },
            { w: 'drones', bay: [[.70, .62]], n: 5, r: .035, gun: 'bolt', rof: [500, 1000], col: '190,255,120', core: '245,255,230' },
            { w: 'damp', from: dare, gap: [2200, 3600], col: '190,140,255', dur: [2200, 3400] },
            { w: 'rep', from: [[.30, .30]], to: [[.72, .60], [.78, .62]], fixed: true, kind: 'armor', gap: [3200, 5200], col: '170,255,120', core: '240,255,225', plus: '210,255,170', dur: [3000, 4500] }
          ] };
        }
      },
      jove: {
        src: CF + '6sMmnThOOVFPnaRGGoUymm/3d6ab06611558fc221171968e2dc45f7/Jove_Screenshot.png', w: 1543, h: 799, focus: [.42, .5],
        sun: [.852, .456, '235,240,170', 1.1],
        engines: [[.505, .444, 1], [.493, .482, .8], [.322, .369, .6], [.54, .519, .6], [.687, .535, .5], [.716, .444, .4]],
        engine: '170,255,150', hull: [[.09, .55], [.17, .54], [.26, .52], [.34, .50], [.41, .47], [.47, .45]], fx: 'jove',
        /* Jove: the Battle of Vak'Atioth. The Amarr Navy's battleships and heavy cruisers warp in from the left, the way
           the Jovian fleet is heading. The Jovian Mothership fires blast after blast from its bow, each one killing a
           battleship outright; wings of nimble Jove frigates dive into the Amarr ships, webbing and pointing them while
           they fire; the Jove cruisers support with laser fire from range, and the big ship on the right joins in.
           Amarr lasers answer on the Jovian shields, which glow and draw in as they recover. */
        battle: function () {
          var cruisers = [[.30, .37], [.535, .545], [.68, .54], [.715, .44]];
          return { space: [[0, 0, .6, .38], [0, .62, .6, 1], [0, .38, .05, .62]], foe: [], foeSide: .05, margin: 6, tank: 'shield', shield: '170,255,190', foeShield: '255,214,160', foeEngine: '255,200,120',
            own: [[.20, .50], [.32, .46], [.42, .46], [.80, .52]].concat(cruisers),
            foes: [
              { name: 'Apocalypse', who: 'Amarr Navy', race: 'amarr', cls: 'bs', w: 'beam', col: '255,190,90', core: '255,245,220', width: 2, dur: [1000, 1500], gap: [2400, 3800] },
              { name: 'Apocalypse Navy Issue', who: 'Amarr Navy', race: 'amarr', cls: 'bs', w: 'beam', col: '255,170,80', core: '255,240,215', width: 2, dur: [1000, 1500], gap: [2400, 3800] },
              { name: 'Omen Navy Issue', who: 'Amarr Navy', race: 'amarr', cls: 'cruiser', w: 'pulse', col: '255,160,80', core: '255,235,210', width: 1.3, gap: [1600, 2600] }
            ],
            tags: [{ p: [.26, .47], name: 'Jovian Mothership', who: 'Jove', r: 70 }],
            reps: { kind: 'shield', col: '170,255,190', at: [[.26, .50, 3], [.40, .46, 2.4], [.80, .52, 1.6], [.30, .37, .8], [.535, .545, .8], [.68, .54, .8]] },
            groups: [
            { w: 'lance', from: [[.09, .545], [.20, .52]], prefer: 'bs', needs: true, gap: [5000, 8000], col: '170,255,190', core: '255,255,255', width: 3.4, dur: 2200, charge: .35, dmg: 99 },
            { w: 'beam', from: cruisers, gap: [900, 1800], col: '150,255,170', core: '240,255,240', width: 1.5, dur: [1200, 1800] },
            { w: 'beam', from: [[.75, .50], [.82, .53]], gap: [1500, 2800], col: '160,255,180', core: '240,255,240', width: 2, dur: [1200, 1800] },
            { w: 'drones', fighter: true, glyph: { race: 'jove', cls: 'frigate', name: 'Frigate wing', who: 'Jove' }, bay: [[.30, .37], [.535, .545]], n: 5, r: .03, gun: ['laser', 'laser', 'web', 'point'], rof: [500, 1000], speed: .00022, stay: [20000, 30000], col: '150,255,170', core: '240,255,240' }
          ] };
        }
      },
      drifters: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/3fBJkHhbRML0Iw5C3gu9na/131fbe61d2ab2146a0b5cb63e91ffd21/Screenshot_NoCopy_1920x1080.jpg', w: 1920, h: 1080, focus: [.58, .45],
        sun: [.71, .42, '210,255,235', 1.4],
        engines: [[.07, .112, .5], [.189, .1, .5], [.318, .318, .5], [.073, .547, .5], [.434, .524, .5]],
        engine: '170,230,255', fx: 'drifters',
        /* Drifters: a Drifter-held structure under attack by a capsuleer Crisis response fleet (the ships top left in the
           picture, and more warping in from the left). Drifter battleships hold position round it, firing their primary
           weapon (pale beams) behind a blue overshield that takes the hits; when an overshield breaks, that battleship's
           superweapon answers: a charge, then one beam that kills a battleship outright. Autothysian Lancers, cruiser-
           sized scouts in groups of five, orbit close and burn targets with EM/thermal fire. The response fleet
           (Apocalypse, Raven, Megathron, Tempest, with Guardian and Basilisk logistics) fires on the overshields. */
        battle: function () {
          var caps = [[.07, .112], [.189, .1], [.318, .318]];
          function db(pos) { return { space: [[0, .15, .45, .95]], pos: pos, name: 'Drifter Battleship', who: 'Vigilant Tyrannos', race: 'drifter', cls: 'bs', os: true, dd: true, w: 'beam', col: '170,255,240', core: '255,255,255', width: 1.6, dur: [900, 1400], gap: [1800, 3000] }; }
          return { foe: caps, foeShips: true, foeSide: .1, margin: 5, tank: 'shield', shield: '200,255,240', foeShield: '170,210,255', foeEngine: '150,200,255',
            own: [[.70, .40], [.62, .30], [.78, .55]],
            allies: [db([.86, .24]), db([.88, .70]), db([.55, .14])],
            foes: [
              { name: 'Apocalypse', who: 'Crisis response fleet', race: 'amarr', cls: 'bs', w: 'beam', col: '255,190,90', core: '255,245,220', width: 2, dur: [1000, 1500], gap: [2200, 3400] },
              { name: 'Raven', who: 'Crisis response fleet', race: 'caldari', cls: 'bs', w: 'missile', warhead: 'scourge', volley: 4, big: true, mdur: [1300, 1900], col: '255,226,170', smoke: '190,200,210', gap: [2600, 3800] },
              { name: 'Megathron', who: 'Crisis response fleet', race: 'gallente', cls: 'bs', w: 'bolt', burst: 4, col: '120,255,170', core: '235,255,240', gap: [1500, 2600] },
              { name: 'Tempest', who: 'Crisis response fleet', race: 'minmatar', cls: 'bs', w: 'shell', col: '255,190,110', gap: [1200, 2200] },
              { name: 'Guardian', who: 'Crisis response logistics', race: 'amarr', cls: 'cruiser', logi: 'armor', col: '255,200,110', plus: '255,225,160' },
              { name: 'Basilisk', who: 'Crisis response logistics', race: 'caldari', cls: 'cruiser', logi: 'shield', col: '120,190,255', plus: '190,230,255' }
            ],
            reps: { kind: 'shield', col: '200,255,240', at: [[.70, .40, 2.2], [.62, .30, 1.6], [.78, .55, 1.6]] },
            groups: [
            { w: 'drones', glyph: { race: 'drifter', cls: 'cruiser', name: 'Autothysian Lancer', who: 'Drifters' }, bay: [[.86, .24], [.88, .70]], n: 5, r: .03, gun: 'laser', rof: [600, 1100], speed: .0002, col: '170,255,240', core: '255,255,255' },
            { w: 'drones', glyph: { race: 'drifter', cls: 'cruiser', name: 'Autothysian Lancer', who: 'Drifters' }, bay: [[.55, .14]], n: 5, r: .03, gun: 'laser', rof: [600, 1100], speed: .0002, col: '170,255,240', core: '255,255,255' },
            { w: 'rail', from: caps, gap: [900, 1800], col: '150,220,255', core: '235,250,255', hit: true },
            { w: 'missile', warhead: 'scourge', from: caps, gap: [1600, 2800], volley: 3, small: true, col: '255,226,170', smoke: '170,190,190', hit: true }
          ] };
        }
      },
      mordus: {
        src: 'https://content.eveonline.com/www/newssystem/media/66191/1/battleship.jpg', w: 1400, h: 718, crop: [0, 0, 1, .875], focus: [.46, .45],
        sun: [.831, .487, '190,225,255', .8],
        engines: [[.603, .598, .7], [.632, .593, .7], [.567, .608, .6], [.722, .517, .5]],
        engine: '255,180,110', deck: [[.325, .368], [.325, .425], [.369, .511], [.422, .568], [.50, .606]], fx: 'mordus',
        /* Mordu's Legion: a missile boat and its escorts holding Guristas in place. No turrets and no drones. The
           Barghest's seven launchers (the three racks under its flank and the hatches on its deck) fire cruise missiles
           together; with its missile velocity bonus they reach the target fast and nearly straight. Its long-range warp
           disruptors (from the masts on its deck), and the two Garmur escorts' scramblers and light missiles, hold the
           Guristas when they try to warp off: the warp drive spools up and collapses. A Guristas ship that is not
           pointed gets away. Rattlesnakes, Gilas and Worms fire missiles back on the Barghest's shields. */
        battle: function () {
          var launchers = [[.5725, .542], [.6025, .525], [.6325, .517], [.40, .27], [.43, .27], [.46, .272], [.365, .453]];
          var masts = [[.48, .325], [.515, .329], [.545, .32], [.565, .315]], garmur = [[.565, .257], [.735, .453]];
          return { salvage: { p: .7 }, space: [[.02, .02, .98, .2], [0, .7, .3, .87], [.82, .5, 1, .87], [0, .2, .07, .7]], foe: [], foeSide: .15, margin: 4, tank: 'shield', shield: '150,200,255', foeShield: '255,220,150', foeEngine: '255,214,120',
            own: [[.45, .40], [.55, .45], [.62, .50], [.38, .55], [.565, .257], [.735, .453]],
            foes: [
              { name: 'Rattlesnake', who: 'Guristas Pirates', race: 'guristas', cls: 'bs', w: 'missile', warhead: 'scourge', volley: 4, col: '255,214,120', smoke: '190,180,160', gap: [2400, 3800], runner: true },
              { name: 'Gila', who: 'Guristas Pirates', race: 'guristas', cls: 'cruiser', w: 'missile', warhead: 'scourge', volley: 3, small: true, col: '255,214,120', smoke: '190,180,160', gap: [1800, 3000], runner: true },
              { name: 'Worm', who: 'Guristas Pirates', race: 'guristas', cls: 'frigate', w: 'missile', warhead: 'scourge', volley: 2, small: true, col: '255,220,140', smoke: '190,180,160', gap: [1500, 2600], runner: true }
            ],
            tags: [{ p: [.52, .40], name: 'Barghest', who: "Mordu's Legion", r: 70 }, { p: [.565, .257], name: 'Garmur', who: "Mordu's Legion", r: 14 }],
            reps: { kind: 'shield', col: '150,205,255', at: [[.45, .38, 1.3], [.55, .45, 1.3], [.38, .55, 1.1], [.565, .257, .5], [.735, .453, .5]] },
            groups: [
            { w: 'missile', warhead: 'scourge', salvo: true, from: launchers, gap: [2600, 3800], big: true, mdur: [550, 800], bend: .12, col: '255,200,130', smoke: '190,190,200' },
            { w: 'point', from: masts, gap: [1800, 3000], col: '255,110,80', dur: [5000, 8000] },
            { w: 'point', scram: true, from: garmur, gap: [2400, 4000], col: '255,140,90', dur: [3000, 5000] },
            { w: 'missile', warhead: 'scourge', from: garmur, gap: [1400, 2400], volley: 3, small: true, mdur: [450, 700], bend: .15, col: '255,220,160', smoke: '180,180,190' }
          ] };
        }
      },
      triglavian: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/7tihxujk7hbdvzXj9CksWl/b3297a2f554e1e5dbf20b629bb81fcc6/Screenshot_4K_-_3840_x_2160_2.jpg', w: 3840, h: 2160, focus: [.55, .4],
        patch: [[.51, .565, .96, .765, 0, .2, .14, .2]], /* the event title printed at the lower right */
        sun: [.335, .369, '205,225,255', 1.1], glow: [[.8, .2, '255,110,60', .5]],
        engines: [[.234, .505, 1], [.253, .573, .9], [.373, .649, .8], [.195, .69, .6]],
        engine: '150,200,255', leshak: [.737, .376], hot: [[.764, .394], [.79, .323], [.681, .165]], fx: 'triglavian',
        /* Triglavian Collective against EDENCOM. The Leshak's disintegrator ramps up on one EDENCOM ship after another,
           burning hotter the longer it holds; Triglavian drones carry little disintegrators of their own; a logistics
           ship runs a remote armour beam to the Leshak. EDENCOM (the ships in the picture, and Thunderchilds,
           Stormbringers and Skybreakers coming in) answers with vorton lightning that crawls over Triglavian armour. */
        battle: function () {
          var tri = [[.678, .388], [.66, .40], [.70, .37], [.681, .165]], eden = [[.335, .37], [.35, .505], [.30, .47], [.207, .683], [.317, .232], [.418, .198]];
          return { space: [[0, 0, .45, 1]], foe: eden, foeShips: true, tank: 'armor', foeShield: '150,210,255', foeEngine: '170,220,255', own: tri,
            foes: [
              { name: 'Thunderchild', who: 'EDENCOM', race: 'edencom', cls: 'bs', w: 'arc', jumps: 1, col: '120,190,255', core: '235,248,255', gap: [2600, 4000], to: tri },
              { name: 'Stormbringer', who: 'EDENCOM', race: 'edencom', cls: 'cruiser', w: 'arc', jumps: 1, col: '140,200,255', core: '240,250,255', gap: [2200, 3400], to: tri },
              { name: 'Skybreaker', who: 'EDENCOM', race: 'edencom', cls: 'frigate', w: 'arc', jumps: 0, col: '150,210,255', core: '255,255,255', gap: [1800, 3000], to: tri }
            ],
            tags: [{ p: [.70, .36], name: 'Leshak', who: 'Triglavian Collective', r: 40 }],
            reps: { kind: 'armor', col: '255,120,90', at: [[.70, .38, 1.6], [.66, .40, 1.3], [.76, .40, 1.3], [.681, .165, 1.1]] },
            groups: [
            { w: 'ramp', from: tri, to: eden, gap: [1400, 2600], col: '255,80,50', core: '255,230,200', width: 1.6, dur: [2600, 4200] },
            { w: 'ramp', from: [[.681, .165]], to: eden, gap: [3000, 5000], col: '255,110,70', core: '255,235,210', width: 1.1, dur: [2000, 3200] },
            { w: 'drones', bay: [[.70, .37], [.66, .40]], n: 5, r: .035, gun: 'ramp', rof: [1300, 2200], col: '255,90,60', core: '255,225,200' },
            { w: 'rep', from: [[.70, .175]], to: [[.73, .38], [.76, .40]], fixed: true, kind: 'armor', gap: [3500, 5500], col: '255,90,60', core: '255,225,210', plus: '255,150,110', dur: [3000, 4500] },
            { w: 'arc', from: [[.40, .47], [.207, .683], [.317, .232]], to: [[.72, .37], [.76, .39], [.70, .16], [.66, .42]], gap: [1800, 3400], jumps: 1, col: '120,190,255', core: '235,248,255', hit: true }
          ] };
        }
      },
      edencom: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/3xW5oTqArXa3QqyAZPgLyR/579fcba77e948088ae010d1d00ba0d56/Screenshot_4K_-_3840_x_2160__1_.jpg', w: 3840, h: 2160, focus: [.5, .42],
        patch: [[.165, .59, .611, .745, 0, .2, .1, .25, .78]], /* the event title printed at the lower left */
        sun: [.185, .524, '210,230,255', 1.2], glow: [[.473, .353, '255,150,220', .35]],
        engines: [[.82, .62, 1], [.81, .685, 1], [.745, .75, .9], [.814, .424, .6]],
        engine: '170,220,255', coils: [[.562, .547], [.675, .576]], fx: 'edencom',
        /* EDENCOM against the Triglavian Collective. Vorton projectors throw chain lightning through the Triglavian ships,
           jumping from one to the next, and small vorton drones crackle at them up close. The Triglavians (the ships in
           the picture, and Leshaks, Vedmaks, Kikimoras and Damaviks coming in, with a Rodiva repairing them) answer with
           disintegrators ramping up on EDENCOM's shields; the shield boosters pulse back. */
        battle: function () {
          var eden = [[.562, .547], [.675, .576], [.80, .43]], tri = [[.258, .365], [.473, .353], [.185, .524], [.163, .31], [.493, .347], [.19, .29]];
          var mine = [[.62, .58], [.70, .62], [.66, .53], [.80, .43]];
          return { space: [[0, 0, .5, 1]], foe: tri, foeShips: true, tank: 'shield', shield: '150,210,255', foeShield: '255,130,100', foeEngine: '255,110,70', own: mine,
            foes: [
              { name: 'Leshak', who: 'Triglavian Collective', race: 'trig', cls: 'bs', w: 'ramp', col: '255,80,50', core: '255,230,200', width: 1.3, dur: [2200, 3400], gap: [3200, 4600] },
              { name: 'Vedmak', who: 'Triglavian Collective', race: 'trig', cls: 'cruiser', w: 'ramp', col: '255,100,60', core: '255,230,200', width: 1, dur: [1800, 2800], gap: [2600, 4000] },
              { name: 'Kikimora', who: 'Triglavian Collective', race: 'trig', cls: 'destroyer', w: 'ramp', col: '255,110,70', core: '255,235,210', width: .8, dur: [1500, 2400], gap: [2200, 3400] },
              { name: 'Damavik', who: 'Triglavian Collective', race: 'trig', cls: 'frigate', w: 'ramp', col: '255,120,80', core: '255,235,210', width: .7, dur: [1200, 2000], gap: [2000, 3200] },
              { name: 'Rodiva', who: 'Triglavian Collective logistics', race: 'trig', cls: 'cruiser', logi: 'armor', col: '255,90,60', plus: '255,150,110' }
            ],
            reps: { kind: 'shield', col: '150,215,255', at: [[.62, .58, 1.6], [.70, .62, 1.4], [.80, .43, 1.1], [.562, .547, 1.1], [.675, .576, 1.1]] },
            groups: [
            { w: 'arc', from: eden, to: tri, gap: [900, 1800], jumps: 2, col: '110,190,255', core: '240,250,255' },
            { w: 'arc', from: [[.80, .43]], to: tri, gap: [2200, 3600], jumps: 1, col: '150,210,255', core: '255,255,255' },
            { w: 'drones', bay: [[.675, .576], [.80, .43]], n: 4, r: .03, gun: 'arc', rof: [700, 1300], col: '140,200,255', core: '240,250,255' },
            { w: 'ramp', from: tri, to: mine, gap: [2200, 3800], col: '255,80,50', core: '255,230,200', width: 1.3, dur: [2200, 3600], hit: true }
          ] };
        }
      },
      ore: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/5jEemzGwlrGV53LUeZHpiI/1bc0bf24de4410750d54885037426915/2025.11.13.11.49.png', w: 1920, h: 1080, focus: [.42, .45],
        sun: [.58, .27, '255,214,160', 1.0], glow: [[.56, .38, '120,220,190', .35]],
        engines: [[.25, .63, .7], [.265, .638, .6], [.23, .615, .5], [.275, .645, .5], [.08, .55, .5]],
        engine: '150,200,255', foreman: [.3, .6], rocks: [[.56, .38, .12], [.12, .25, .06], [.9, .6, .06], [.93, .85, .05], [.68, .85, .05], [.3, .15, .05], [.93, .09, .04], [.21, .43, .05]], fx: 'ore',
        /* ORE: mining, and nothing else. The Pioneer (it fits up to three mining lasers, at the longest mining range of
           any ship) cuts into the rock with three beams: ore dust drifts back, prismatic glints flicker on the face, and
           now and then a critical mining hit throws a golden burst and a chunk of ore back to the hold. Its mining drones
           fill their holds at the face and fly home to unload. Around it, the belt is worked by a mining fleet in their
           real hulls (CCP's renders): a Hulk, a Mackinaw and a Skiff (exhumers) and a Covetor, a Retriever and a
           Procurer (barges), each parked by a rock with its strip miners running (three, two or one, cycling together),
           and an Orca in the middle keeping everyone boosted. */
        battle: function () {
          var heads = [[.365, .561], [.38, .555], [.372, .565]], face = [[.579, .261], [.56, .30], [.60, .32], [.54, .27]];
          function miner(pos, name, who, at, n) { // parked by its rock, facing it, strip miners cycling almost without a break
            return { pos: pos, name: name, who: who, race: 'ore', cls: 'bc', scale: 1.6, far: .04, hd: Math.atan2((at[1] - pos[1]) * .5625, at[0] - pos[0]), n: n,
                     w: 'mine', at: at, col: '255,190,100', core: '255,240,210', dust: '230,200,140', width: 1.05, crit: n >= 3, dur: [9000, 13000], gap: [9600, 13600] }; }
          return { foe: [], margin: 0, tank: 'shield', shield: '170,215,255',
            tags: [{ p: [.30, .64], name: 'Pioneer', who: 'ORE mining destroyer', r: 60 }],
            allies: [
              miner([.18, .32], 'Hulk', 'Exhumer', [.215, .44], 3),
              miner([.29, .22], 'Skiff', 'Exhumer', [.33, .36], 1),
              miner([.37, .07], 'Procurer', 'Mining barge', [.43, .145], 1),
              miner([.69, .085], 'Mackinaw', 'Exhumer', [.635, .155], 2),
              miner([.785, .30], 'Covetor', 'Mining barge', [.725, .40], 3),
              miner([.74, .67], 'Retriever', 'Mining barge', [.69, .585], 2),
              { pos: [.755, .49], name: 'Orca', who: 'Industrial command ship', race: 'ore', cls: 'bs', scale: 1.2, far: .04, hd: 3.4 }
            ],
            groups: [
            { w: 'mine', from: heads, to: face, fixed: true, gap: [600, 1400], col: '255,210,120', core: '255,250,225', dust: '230,200,140', width: 1.5, dur: [2600, 4600], crit: true, prism: true },
            { w: 'survey', from: [[.30, .62]], to: [[.30, .62]], fixed: true, gap: [7000, 10000], r: .16 },
            { w: 'drones', mine: true, at: [.56, .30], bay: [[.33, .60]], n: 5, r: .03, gun: 'mine', rof: [900, 1600], hold: [6000, 9000], stay: [3600000, 3600000], speed: .00011, col: '255,220,150', core: '255,250,225', dust: '230,200,140', crit: true }
          ] };
        }
      },
      sisters: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/4P6wmKL4QcE1hxX1Bxxh5U/dcba133ed7baf05940d2f9ea4bb51e85/Pioneer__3_.png', w: 2560, h: 1369, focus: [.5, .45],
        sun: [.95, .88, '255,190,190', 1.2], glow: [[.15, .2, '200,40,60', .35]],
        engines: [[.742, .563, 1], [.756, .607, 1], [.723, .642, .8], [.686, .563, .9]],
        engine: '150,200,255', halo: [.69, .56], hullbox: [.2, .18, .82, .78], fx: 'sisters',
        /* Sisters of EVE: scanning. The Odysseus launches eight probes from its launcher bays; they fly out to a
           formation round a cosmic signature and scan, the result tightening from red to green as the formation closes
           in, until the site is named (relic, data, gas, wormhole, combat). Its directional scanner sweeps the sky now
           and then. When Sleepers come at it, the three turret domes on its flank fire, its drones go out, and its
           armour repairers answer their hits. */
        battle: function () {
          var domes = [[.466, .458], [.486, .468], [.506, .478]], bays = [[.605, .505], [.632, .522]];
          return { space: [[0, 0, 1, .17], [0, .17, .2, 1], [0, .75, .5, 1], [.85, 0, 1, .35]], foe: [], foeSide: .1, margin: 2, tank: 'armor', foeShield: '210,215,200', foeEngine: '255,240,200',
            own: [[.45, .42], [.55, .47], [.62, .55], [.38, .42]],
            foes: [
              { name: 'Awakened Patroller', who: 'Sleepers', race: 'sleeper', cls: 'cruiser', w: 'beam', col: '255,240,200', core: '255,255,255', width: 1.2, dur: [800, 1200], gap: [2200, 3600] },
              { name: 'Emergent Watchman', who: 'Sleepers', race: 'sleeper', cls: 'frigate', w: 'pulse', col: '255,235,190', core: '255,255,255', width: .9, gap: [1800, 3000] }
            ],
            tags: [{ p: [.50, .45], name: 'Odysseus', who: 'Sisters of EVE expedition command ship', r: 60 }],
            probes: { from: bays, ship: [.45, .45], zones: [[.08, .04, .7, .15], [.03, .3, .16, .7]], sites: ['Relic Site', 'Data Site', 'Gas Site', 'Wormhole', 'Combat Site'] },
            reps: { kind: 'armor', col: '255,170,170', at: [[.45, .42, 1.5], [.55, .47, 1.6], [.62, .55, 1.3], [.38, .42, 1.2]] },
            groups: [
            { w: 'shipscan', from: [[.56, .49]], needs: true, gap: [7000, 11000] },
            { w: 'pulse', from: domes, gap: [900, 1800], col: '255,120,120', core: '255,235,235', width: 1.3 },
            { w: 'drones', bay: [[.55, .50]], n: 5, r: .035, gun: 'laser', rof: [500, 1000], col: '255,150,150', core: '255,240,240' }
          ] };
        }
      },
      concord: {
        src: 'https://images.ctfassets.net/7lhcm73ukv5p/lgcy-img-11f5667e042f4bca/c5ad445a453100c2c105321aab4721af/CONCORD_PACIFIER.jpg', w: 1920, h: 1031, crop: [0, 0, 1, .955], focus: [.5, .45],
        patch: [[.015, .855, .235, 1, 0, -.35, .12, .4]], /* the CONCORD Aerospace logo, bottom left (the copyright line is cropped off) */
        sun: [.93, .1, '200,225,255', 1.0], glow: [[.85, .2, '150,190,255', .3]],
        engines: [[.627, .456, 1], [.637, .471, .9], [.624, .632, .6], [.25, .288, .9], [.235, .332, .6], [.637, .222, .6], [.795, .271, .6]],
        engine: '170,215,255', strobes: [[.55, .47], [.58, .44], [.24, .28], [.62, .22], [.78, .26]], fx: 'concord',
        /* CONCORD hulls as capsuleers fly them: all they do is hotdrop, one target after another. A target lands on grid
           beside the Pacifier on the left (a covert ops frigate that can fit a covert cyno), which decloaks, scrams it
           and lights a covert cynosural field. The Marshal (CONCORD's black ops battleship) always jumps in first, with
           one or two of Sin, Redeemer, Widow, Panther, and opens a covert jump portal; through it come an Enforcer and
           another Pacifier every time, plus stealth bombers and recons (Purifier, Manticore, Nemesis, Hound bombing with Electron, Concussion, Scorch and Shrapnel bombs;
           Arazu, Falcon, Rapier, Pilgrim pointing, jamming, webbing, neuting). The target dies, its pod usually too;
           everyone cloaks, and a few seconds later the next target lands. The notification log reports each step. */
        battle: function () {
          var T = function (o) { o.who = o.who || 'Target'; o.runner = true; return o; };
          return { space: [[0, .45, .45, .95], [0, 0, .15, .45]], foe: [], margin: 0, foeSide: .1, scale: 1.2, podKill: .75, tank: 'shield', shield: '170,210,255', foeShield: '255,200,160', foeEngine: '255,150,100',
            tags: [{ p: [.60, .47], name: 'Pacifier', who: 'CONCORD covert ops', r: 50 }],
            drop: {
              scout: [.24, .30], scoutName: 'Pacifier', land: [[.14, .38, .40, .54]], first: 1200, landWait: 2000, gap: [900, 1700],
              pointCol: '255,120,90', cynoCol: '190,150,255',
              alt: { side: 1, ship: { name: 'Pacifier', who: 'CONCORD covert ops', race: 'concord', cls: 'frigate' } },
              victims: [
                T({ name: 'Rattlesnake', who: 'Target, ratting', race: 'guristas', cls: 'bs', w: 'missile', warhead: 'scourge', volley: 3, col: '255,214,120', smoke: '190,180,160', gap: [2400, 3600] }),
                T({ name: 'Orca', who: 'Target, boosting miners', race: 'ore', cls: 'bs' }),
                T({ name: 'Tengu', who: 'Target, ratting', race: 'caldari', cls: 'cruiser', w: 'missile', warhead: 'scourge', volley: 3, small: true, col: '255,226,170', gap: [1800, 3000] }),
                T({ name: 'Ishtar', who: 'Target, ratting', race: 'gallente', cls: 'cruiser', w: 'bolt', burst: 3, col: '120,255,190', gap: [1600, 2800] }),
                T({ name: 'Vargur', who: 'Target, ratting', race: 'minmatar', cls: 'bs', w: 'auto', col: '255,200,120', gap: [1400, 2400] }),
                T({ name: 'Porpoise', who: 'Target, boosting miners', race: 'ore', cls: 'cruiser' })
              ],
              blops: [
                { name: 'Marshal', who: 'CONCORD black ops', lead: true, race: 'concord', cls: 'bs', w: 'beam', col: '255,214,120', core: '255,248,225', width: 2.2, dur: [1000, 1500], gap: [1600, 2600] },
                { name: 'Sin', who: 'Black ops', race: 'gallente', cls: 'bs', w: 'bolt', burst: 4, col: '120,255,190', core: '235,255,245', gap: [1200, 2200] },
                { name: 'Redeemer', who: 'Black ops', race: 'amarr', cls: 'bs', w: 'beam', col: '255,160,70', core: '255,240,215', width: 2.2, dur: [1000, 1500], gap: [1600, 2600] },
                { name: 'Widow', who: 'Black ops', race: 'caldari', cls: 'bs', w: 'missile', warhead: 'scourge', volley: 4, big: true, mdur: [900, 1300], col: '255,226,170', smoke: '190,200,210', gap: [2000, 3200] },
                { name: 'Panther', who: 'Black ops', race: 'minmatar', cls: 'bs', w: 'shell', col: '255,190,110', gap: [900, 1800] }
              ],
              bridge: [
                { name: 'Purifier', who: 'Stealth bomber', race: 'amarr', cls: 'frigate', w: 'bomb', col: '140,190,255', dmg: .25, gap: [3200, 5000], speed: .00022 },
                { name: 'Manticore', who: 'Stealth bomber', race: 'caldari', cls: 'frigate', w: 'bomb', col: '215,222,235', dmg: .25, gap: [3200, 5000], speed: .00022 },
                { name: 'Nemesis', who: 'Stealth bomber', race: 'gallente', cls: 'frigate', w: 'bomb', col: '255,130,60', dmg: .25, gap: [3200, 5000], speed: .00022 },
                { name: 'Hound', who: 'Stealth bomber', race: 'minmatar', cls: 'frigate', w: 'bomb', col: '255,205,90', dmg: .25, gap: [3200, 5000], speed: .00022 },
                { name: 'Arazu', who: 'Force recon', race: 'gallente', cls: 'cruiser', w: 'point', col: '255,120,90', dur: [6000, 9000], gap: [6000, 9000], speed: .00018 },
                { name: 'Falcon', who: 'Force recon', race: 'caldari', cls: 'cruiser', w: 'ecm', gap: [1400, 2400], speed: .00018 },
                { name: 'Rapier', who: 'Force recon', race: 'minmatar', cls: 'cruiser', w: 'web', col: '205,170,255', dur: [5000, 8000], gap: [5000, 8000], speed: .00018 },
                { name: 'Pilgrim', who: 'Force recon', race: 'amarr', cls: 'cruiser', w: 'neut', col: '230,60,60', core: '255,170,150', dur: [2000, 3000], gap: [2500, 4000], speed: .00018 },
                { name: 'Enforcer', who: 'CONCORD force recon', always: true, race: 'concord', cls: 'cruiser', w: 'beam', col: '255,214,120', core: '255,248,225', width: 1.4, dur: [900, 1300], gap: [1400, 2400], speed: .00018 },
                { name: 'Pacifier', who: 'CONCORD covert ops', always: true, race: 'concord', cls: 'frigate', w: 'point', scram: true, col: '200,140,255', dur: [5000, 8000], gap: [6000, 9000], speed: .00024 }
              ]
            },
            groups: [] };
        }
      },
      photon: {
        src: CF + 'HSFn7BtofAgfOSP9ADi2T/0aa603fce4c875dd04788168c58311c0/corporations.jpg', w: 1920, h: 1080, focus: [.5, .42],
        engines: [], engine: '160,215,255', fx: 'photon',
        /* Photon: the station's defences against raiders: railguns, a few beams, missiles and a flight of laser drones.
           Raider autocannons burst on the station's shields, and the shield boosters pulse back. */
        battle: function () {
          var def = [[.73, .51], [.60, .27], [.33, .27], [.45, .45], [.55, .55], [.49, .33]];
          var foe = [[.03, .39], [.07, .43], [.12, .62], [.95, .15], [.97, .75]];
          return { foe: foe, tank: 'shield', shield: '140,220,255', foeShield: '255,190,150', foeEngine: '255,150,100',
            reps: { kind: 'shield', col: '140,220,255', at: [[.73, .51, 1.3], [.60, .27, 1.2], [.33, .27, 1.2], [.45, .45, 1.4], [.55, .55, 1.3], [.49, .33, 1.2]] },
            groups: [
            { w: 'rail', from: def, to: foe, gap: [500, 1300], col: '120,210,255', core: '235,250,255' },
            { w: 'beam', from: [[.60, .27], [.73, .51]], to: foe, gap: [1800, 3200], col: '110,220,255', core: '235,252,255', width: 1.8, dur: [800, 1300] },
            { w: 'missile', from: [[.33, .27], [.45, .45]], to: foe, gap: [1500, 2600], volley: 3, col: '220,240,255', smoke: '170,185,200' },
            { w: 'drones', bay: [[.45, .45], [.55, .55]], n: 7, r: .035, gun: 'laser', rof: [500, 1000], col: '140,220,255', core: '235,250,255' },
            { w: 'auto', from: foe, to: def, gap: [1000, 2200], col: '255,190,120', hit: true }
          ] };
        }
      }
    };
    // a scene picked by name (Site admin, a board's admin, or the visitor's own), else the theme's;
    // Wrecklog's own colours and your own colours get Photon's
    var key = document.body.getAttribute('data-scene') || document.body.getAttribute('data-theme'); if (!ART[key]) key = 'photon';
    var A = ART[key];
    var old = document.getElementById('scene'); if (old) old.remove();
    // the admin turned it off (no body.thscene), or this visitor did in Display settings (html.nosc)
    if (!document.body.classList.contains('thscene') || document.documentElement.classList.contains('nosc')) return;
    function mine() { return window.__essScene === gen; }

    var root = document.createElement('div'), cam = document.createElement('div'), img = new Image(), fx = document.createElement('canvas'), shade = document.createElement('div'), near = document.createElement('canvas'), bat = document.createElement('canvas');
    root.id = 'scene'; root.className = 'scene-' + (ART[key] ? key : 'photon'); root.setAttribute('aria-hidden', 'true');
    cam.className = 'sc-cam'; img.className = 'sc-img'; fx.className = 'sc-fx'; shade.className = 'sc-shade'; near.className = 'sc-near'; bat.className = 'sc-battle';
    img.alt = ''; img.decoding = 'async';
    cam.appendChild(img); cam.appendChild(fx); root.appendChild(cam); root.appendChild(shade); root.appendChild(bat); root.appendChild(near);
    document.body.insertBefore(root, document.body.firstChild);
    var g = fx.getContext('2d'), gb = bat.getContext('2d'), bdpr = 1;

    var W = 0, H = 0, BW = 0, BH = 0, k = 1, last = 0, t0 = performance.now(), mx = 0, my = 0, tx = 0, ty = 0, running = false;
    var BLEED = 1.07, TALL = 1.42; // wider than the window for the drift, much taller so scrolling pans down through the picture
    var scrollMax = 1, sp = 0, camLeft = 0, camX = 0, camY = 0, camZ = 1, lastB = 0;
    var PACE = .6, bt = 0; // round 6i: the fight and the effects run at 60% of real time (calmer, easier to follow); bt is the battle's own clock
    var lite = false, gaps = [], prev = 0; // lite: set when this computer can't keep up (see loop)

    /* same two sizes as the <link rel="preload"> in ui.php, so the browser fetches the picture once, early.
       Only CCP's image service (ctfassets) resizes; other hosts get the plain file. */
    function pickSrc() { return /ctfassets\.net/.test(A.src) ? A.src + '?fm=webp&q=78&w=' + (window.innerWidth >= 700 ? 2400 : 1280) : A.src; }
    /* crop: [x0, y0, x1, y1] of the file that is the picture (e.g. to leave out a caption bar). w, h and every
       coordinate in ART are for that visible part. */
    var CR = A.crop || null;
    function layout() {
      W = window.innerWidth; H = window.innerHeight;
      var s = Math.max(W * BLEED / A.w, H * TALL / A.h);
      BW = A.w * s; BH = A.h * s;
      cam.style.width = BW + 'px'; cam.style.height = BH + 'px';
      if (CR) {
        var iw = BW / (CR[2] - CR[0]), ih = BH / (CR[3] - CR[1]);
        cam.style.overflow = 'hidden';
        img.style.inset = 'auto'; img.style.width = iw + 'px'; img.style.height = ih + 'px';
        img.style.left = (-CR[0] * iw) + 'px'; img.style.top = (-CR[1] * ih) + 'px';
      }
      camLeft = (W - BW) * A.focus[0];
      cam.style.left = camLeft + 'px'; cam.style.top = '0px'; cam.style.transformOrigin = '0 0';
      paintDust();
      bdpr = Math.min(1.25, window.devicePixelRatio || 1);
      bat.width = Math.round(W * bdpr); bat.height = Math.round(H * bdpr);
      measure();
      k = Math.min(1, 800 / Math.max(BW, BH)); // light layer at low resolution: it is all soft glow, and small canvases are cheap
      fx.width = Math.round(BW * k); fx.height = Math.round(BH * k);
      cache = {};
      frame(performance.now(), true);
    }

    function measure() { scrollMax = Math.max(1, (document.documentElement.scrollHeight || 0) - window.innerHeight); }
    if (window.ResizeObserver) new ResizeObserver(measure).observe(document.body);

    /* the camera: scrolling pans down the picture (from 12% to 88% of the spare height) and pushes in a little;
       the mouse leans it, and it drifts on its own. Runs every frame: it only moves a layer, which is cheap. */
    function camera(t) {
      var target = reduce ? 0 : Math.min(1, Math.max(0, (window.scrollY || 0) / scrollMax)); // no parallax for reduced motion
      sp += (target - sp) * .12;
      tx += (mx - tx) * .05; ty += (my - ty) * .05;
      var spare = Math.max(0, BH - H), drift = reduce ? 0 : 1;
      var y = -spare * (.12 + .76 * sp) + (Math.cos(t / 61000) * H * .008 + ty * H * .01) * drift;
      var x = (Math.sin(t / 53000) * W * .01 + tx * W * .012) * drift;
      var z = 1 + .05 * sp + (reduce ? 0 : .012 * Math.sin(t / 47000));
      /* zoom about the middle of the window: shift by (1 - z) times that point's place in the picture */
      var cx = W / 2 - camLeft, cy = H / 2 - y;
      x += cx * (1 - z); y += cy * (1 - z);
      cam.style.transform = 'translate3d(' + x.toFixed(1) + 'px,' + y.toFixed(1) + 'px,0) scale(' + z.toFixed(4) + ')';
      camX = x; camY = y; camZ = z;
    }
    /* near layer: specks of space dust in front of the art, painted once on a strip two windows tall (the same
       pattern twice, so it wraps without a seam). Scrolling only slides it, faster than the picture: depth for free. */
    function paintDust() {
      var q = rand(404), n = near.getContext('2d'), w = near.width = W, h = H;
      near.height = h * 2; near.style.height = (h * 2) + 'px';
      for (var i = 0; i < 70; i++) {
        var x = q() * w, y = q() * h, z = .25 + q() * .75, a = (.15 + .45 * z) * .6;
        n.fillStyle = 'rgba(' + A.engine + ',' + a.toFixed(3) + ')';
        n.fillRect(x, y, 1 + z * 1.6, 1 + z * 1.6); n.fillRect(x, y + h, 1 + z * 1.6, 1 + z * 1.6);
      }
    }
    function nearDust(t) {
      var y = ((window.scrollY || 0) * .5 + t * .006) % H;
      near.style.transform = 'translate3d(' + (tx * 14).toFixed(1) + 'px,' + (-y).toFixed(1) + 'px,0)';
    }

    /* ===== Battle layer: every faction fighting the way it does in EVE =====
       Shots and particles live in picture fractions, so they stay on the ships as the picture drifts and pans;
       they are drawn on a window-sized canvas (sharp lines) using the camera from camera().
       What takes part (each theme's battle() in ART sets it up):
       - hostiles: the ships the faction is fighting. Some are points in the picture (BAT.foe); a few more fly in
         the open margins beside the page, small and far off with their engines lit, under a red target bracket
         once something locks them. Each has shields, then armour. A hit shows on whichever layer is up: a shield
         patch of shield shell facing the shooter, or the weapon's own damage on the hull (lasers burn glowing spots,
         railgun slugs knock chips off, blaster plasma splashes, projectiles burst, vorton lightning crawls). A ship
         out of armour burns, breaks up in stages and leaves a wreck (its hull broken in two); a capsuleer's pod
         ejects and warps off or is popped; a new one warps in. Ships that are part of the picture (BAT.foeShips)
         take the blast and fight on: they can't vanish from the art.
       - module effects are matched to EVE University's captures of the in-game visuals: webs a pale whirlpool round
         the target and no beam; disruptors two teal strands opening into a cone, scramblers a blue spiral at the
         target; neuts white-pink strands flaring at the target, nos two braided red strands; shield transporters a
         thin blue beam with bright spindles, remote armour a faint thread with gold nanite dust; ECM grey bubbles;
         cloaking a wave of hexagon light along the hull; cynos (covert: white-blue star, rings, flare, green wisps;
         standard: orange fireball in blue wisps); jump drives and bridges (iris, blue sphere, streak); the jump
         portal; thin multi-strand lasers; missile warheads by type. Short-range weapons pick targets within reach.
       - deaths are staged the way EVE draws them (bigBoom()): a flash that lights the scene round it, a white-hot core,
         a fireball rolling out in layers, a fast shockwave, a lens streak across the view from a big hull, burning
         debris flung out trailing fire, then smoke. About one big death in eight goes blue.
       - the field gets cleaned up (BAT.salvage): a while after a wreck forms, the nearest of the faction's ships locks
         it with a tractor beam (a cyan cone, widest at the wreck, light streaming in along it) and hauls it in, then
         a salvager (a thin white beam with bright segments, sparks where it cuts) strips it and the wreck is gone.
       - ships under way light their microwarpdrive as they set off (a flash and bloom ring at the stern), burn with
         an engine plume and leave a fading trail; ship scanners (w 'shipscan') sweep a streaky blue cone of light
         over their target.
       - real ships and real effects (round 6g): every named ship is EVE's own render from CCP's image server, cut out of
         its nebula backdrop in the browser (rend(), cutRender()) and turned so its bow points where it is going; its
         wreck is the same render burnt dark and broken in two. The covert cyno, the jump drive flash (an arrival plays
         it backwards) and the covert jump portal are frames of the in-game effects (EVE University's captures, keyed
         onto black, in fx/). The drawn silhouettes and effects stand in until these have loaded, or if they can't.
       - in the scene (round 6h): a render keeps close to its natural three-quarter pose (mirrored for the other way,
         tilted toward its heading by at most 35 degrees), small hulls are drawn a little larger so they read
         (shipPx), and each is graded toward the theme's light (AMBT) so it sits in the picture. Wrecks are the hull
         burnt grey with embers on the break. Hotdrop arrivals and stations are picked where there is room
         (roomyNear), the gang keeps its distance, and fleet labels show as a ship lands, then fade.
       - pace (round 6i): the battle runs on its own clock (bt) at PACE, 60% of real time, so everything here plays out
         calmer; the faction effects, sun and engines use the same slowed time. BAT.pace overrides it per theme.
       - lit by the scene (round 6j, drawLit): a render is graded once toward the theme's light (rendGrade), then each
         frame it is shaded from the side facing the theme's sun (a touch of the sun's colour there, shadow on the far
         side), exposed for where it is, lightly hazed with the real colour of the backdrop behind it (bgAt, from a small
         readable copy of the art; more for small and far-off ships), and light-wrapped: that colour creeps softly
         over the hull's edges (rendEdge) so it sits in the picture instead of on top of it.
       - a 'Notifications' log in the open margin reports what happens: primaries, warp attempts, kills, pods,
         overshields, scans and every step of a hotdrop (note()).
       - on a page with panels the fight plays out in the space you can see between them (covers(), openSpot()),
         and the log takes a free box clear of the ships (logSpot()).
       - the faction's guns (BAT.groups) and its drones. Drones launch from a bay on a ship one after another, fly
         out, orbit their target firing their own small guns, move on when it dies, and are recalled every so
         often. Fighters fly fast strafing runs instead of orbits. Mining drones fill their holds at the rock and
         fly home to unload.
       - repairs: when the faction's ships take hits, their shield booster or armour repairer cycles on that hull
         (BAT.reps: the shield shell brightens and draws in, or nanite sparkle crawls over the plating), and
         remote repair beams (w 'rep') run the same effect on the friend at the other end.
       - who is who: hostiles of a known type (BAT.foes) are drawn with their race's hull and, once locked, an EVE-style
         label (ship and owner); they fire back with their own weapon, their logistics repair each other, and some try
         to warp off when hurt (a warp disruptor on them makes the warp fail). The faction's own ships outside the
         picture (allies: jumped in, warped in, or placed) are drawn and labelled the same way in blue, and named
         ships in the picture can carry a label too (BAT.tags).
       - scripted moments for some themes: a hotdrop (a covert cyno, black ops jumping in, a bridge for bombers and
         recons; BAT.drop), probe scanning (BAT.probes), Drifter overshields that bring out the superweapon when they
         break (type os/dd). */
    var BAT = A.battle ? A.battle() : null, shots = [], parts = [], sprites = {}, groups = [], hostiles = [], allies = [], later = [], LW = 1;
    // round 6g: fetch the renders of every named ship this theme uses, and the hotdrop's effect sprites
    if (BAT && !reduce) (function walk(o, dep) {
      if (!o || typeof o !== 'object' || dep > 6) return;
      if (Array.isArray(o)) { o.forEach(function (v) { walk(v, dep + 1); }); return; }
      if (typeof o.name === 'string' && TYPEID[o.name]) rend(o.name, lite ? 128 : 256);
      for (var k in o) if (Object.prototype.hasOwnProperty.call(o, k) && o[k] && typeof o[k] === 'object') walk(o[k], dep + 1);
    })(BAT, 0);
    var FXC = BAT && BAT.drop && !reduce ? fxSheet('cyno-covert', 240, 120, 5, 25) : null,  // the covert cyno, a 3 s loop
        FXJ = BAT && BAT.drop && !reduce ? fxSheet('jump-drive', 128, 144, 6, 30) : null,   // a jump drive departure: iris, sphere, streak
        FXP = BAT && BAT.drop && !reduce ? fxSheet('jump-portal', 160, 128, 5, 15) : null;  // the covert jump portal, a loop
    function fxFrame(o, i, loop, x, y, w, h, ax, ay, a, rot) { // frame i of a sheet (fractional i crossfades to the next), added as light
      if (!o || !o.ok || a <= .01) return;
      var i0 = Math.floor(i), u = i - i0;
      gb.save(); gb.translate(x, y); if (rot) gb.rotate(rot); gb.globalCompositeOperation = 'lighter';
      [[i0, 1 - u], [i0 + 1, u]].forEach(function (z) {
        if (z[1] < .02) return; var n = loop ? ((z[0] % o.n) + o.n) % o.n : Math.max(0, Math.min(o.n - 1, z[0]));
        gb.globalAlpha = Math.min(1, a * z[1]); gb.drawImage(o.im, (n % o.cols) * o.fw, Math.floor(n / o.cols) * o.fh, o.fw, o.fh, -w * ax, -h * ay, w, h);
      });
      gb.restore();
    }
    var NOSE = 2.44; // in EVE's renders the camera sits off the bow: the bow points down and to the left, about 140 degrees
    /* the scene's own light, per theme: renders are studio-lit, so each is graded toward it (more for small, far ships) */
    var AMBT = { amarr: '120,92,52', caldari: '72,92,122', gallente: '62,100,92', minmatar: '112,74,52', guristas: '96,90,70', photon: '64,84,116',
                 angel: '150,92,42', bloodraiders: '138,52,38', sansha: '44,72,94', serpentis: '92,110,132', mordus: '72,86,102', triglavian: '124,54,42',
                 edencom: '72,100,142', drifters: '70,110,112', jove: '62,92,62', ore: '94,82,60', sisters: '112,52,58', concord: '62,82,108' };
    var AMB = AMBT[key] || '72,86,106';
    function shipPx(L) { return 1.3 * Math.sqrt(L * LW * 42); } // drawn length: a battleship as before, small hulls a little larger so they read
    function rendPose(hd, mir) { // mirrored when heading right; tilted toward the heading by at most 35 degrees, never spun round
      if (mir === undefined) mir = Math.cos(hd) > 0;
      var base = mir ? Math.PI - NOSE : NOSE, d = Math.atan2(Math.sin(hd - base), Math.cos(hd - base)), rot = Math.max(-.61, Math.min(.61, d));
      return { mir: mir, rot: rot, hd: base + rot };
    }
    function rendTint(R) { // the render's shape in the scene's colour, for the grade
      if (R.tm && R.tmc === AMB) return R.tm;
      var c = document.createElement('canvas'); c.width = R.c.width; c.height = R.c.height; var g = c.getContext('2d');
      g.drawImage(R.c, 0, 0); g.globalCompositeOperation = 'source-in'; g.fillStyle = 'rgb(' + AMB + ')'; g.fillRect(0, 0, c.width, c.height);
      R.tm = c; R.tmc = AMB; return c;
    }
    /* round 6j: ships lit by the scene they are in */
    var ARTC = null; // a small readable copy of the backdrop, to know the colour behind each ship
    (function () {
      if (!A.src || reduce || !BAT) return;
      var im = new Image(); im.crossOrigin = 'anonymous';
      im.onload = function () {
        try { var w = 96, h = Math.max(8, Math.round(96 * (A.h || 1080) / (A.w || 1920))), c = document.createElement('canvas'); c.width = w; c.height = h;
          var g = c.getContext('2d', { willReadFrequently: true }); g.drawImage(im, 0, 0, w, h); ARTC = { w: w, h: h, d: g.getImageData(0, 0, w, h).data }; } catch (e) { ARTC = null; }
      };
      im.src = A.src + (/ctfassets\.net/.test(A.src) ? '?fm=jpg&q=80&w=192' : '');
    })();
    function bgAt(px, py) { // the backdrop's colour at a picture point (averaged over a small patch), else the theme's light
      if (!ARTC) return AMB;
      var cr = CR || [0, 0, 1, 1], fx = cr[0] + Math.max(0, Math.min(1, px)) * (cr[2] - cr[0]), fy = cr[1] + Math.max(0, Math.min(1, py)) * (cr[3] - cr[1]);
      var x0 = Math.round(fx * (ARTC.w - 1)), y0 = Math.round(fy * (ARTC.h - 1)), r = 0, g = 0, b = 0, n = 0;
      for (var dy = -2; dy <= 2; dy++) for (var dx = -2; dx <= 2; dx++) {
        var x = Math.max(0, Math.min(ARTC.w - 1, x0 + dx)), y = Math.max(0, Math.min(ARTC.h - 1, y0 + dy)), i = (y * ARTC.w + x) * 4;
        r += ARTC.d[i]; g += ARTC.d[i + 1]; b += ARTC.d[i + 2]; n++; }
      return Math.round(r / n) + ',' + Math.round(g / n) + ',' + Math.round(b / n);
    }
    function rendGrade(R) { // once per theme: colour pulled toward the scene's light, contrast eased, blacks lifted off pure black
      if (R.gr && R.grc === AMB) return R.gr;
      var c = document.createElement('canvas'); c.width = R.c.width; c.height = R.c.height; var g = c.getContext('2d', { willReadFrequently: true }); g.drawImage(R.c, 0, 0);
      var id = g.getImageData(0, 0, c.width, c.height), d = id.data, am = AMB.split(',').map(Number), av = (am[0] + am[1] + am[2]) / 3 || 1;
      // defringe: pixels on the outline take their colour from the solid hull just inside, so none of the render's old backdrop survives at the edge
      var W2 = c.width, H2 = c.height, sol = new Uint8Array(W2 * H2), x, y, j;
      for (y = 1; y < H2 - 1; y++) for (x = 1; x < W2 - 1; x++) { j = y * W2 + x; sol[j] = d[j * 4 + 3] > 235 && d[(j - 1) * 4 + 3] > 235 && d[(j + 1) * 4 + 3] > 235 && d[(j - W2) * 4 + 3] > 235 && d[(j + W2) * 4 + 3] > 235 ? 1 : 0; }
      var src = new Uint8ClampedArray(d);
      for (y = 0; y < H2; y++) for (x = 0; x < W2; x++) { j = y * W2 + x; if (!d[j * 4 + 3] || sol[j]) continue;
        var r = 0, g2 = 0, b2 = 0, n = 0;
        for (var dy = -3; dy <= 3; dy++) for (var dx = -3; dx <= 3; dx++) { var xx = x + dx, yy = y + dy; if (xx < 0 || yy < 0 || xx >= W2 || yy >= H2) continue; var q = yy * W2 + xx; if (sol[q]) { r += src[q * 4]; g2 += src[q * 4 + 1]; b2 += src[q * 4 + 2]; n++; } }
        if (n) { d[j * 4] = r / n; d[j * 4 + 1] = g2 / n; d[j * 4 + 2] = b2 / n; } else d[j * 4 + 3] *= .5;
        d[j * 4 + 3] *= .9; }
      for (var i = 0; i < d.length; i += 4) {
        if (!d[i + 3]) continue; var lu = d[i] * .3 + d[i + 1] * .59 + d[i + 2] * .11;
        for (var k = 0; k < 3; k++) { var v = (d[i + k] * .72 + lu * .28) * (.6 + .4 * am[k] / av); d[i + k] = Math.min(255, 8 + am[k] * .1 + v * .82); }
      }
      g.putImageData(id, 0, 0); R.gr = c; R.grc = AMB; return c;
    }
    function rendEdge(R) { // a soft band just inside the hull's outline (fading inward), for the light wrap
      if (R.ed) return R.ed;
      var W2 = R.c.width, H2 = R.c.height, a = R.c.getContext('2d').getImageData(0, 0, W2, H2).data, N2 = W2 * H2, D = new Float32Array(N2), x, y, i;
      for (i = 0; i < N2; i++) D[i] = a[i * 4 + 3] > 110 ? 1e6 : 0;
      for (y = 0; y < H2; y++) for (x = 0; x < W2; x++) { i = y * W2 + x; if (!D[i]) continue; // distance to the outside: two chamfer passes
        var m = x ? D[i - 1] + 1 : 0; if (y) { m = Math.min(m, D[i - W2] + 1); if (x) m = Math.min(m, D[i - W2 - 1] + 1.41); if (x < W2 - 1) m = Math.min(m, D[i - W2 + 1] + 1.41); } else m = 0; if (x === 0) m = 0; D[i] = Math.min(D[i], m); }
      for (y = H2 - 1; y >= 0; y--) for (x = W2 - 1; x >= 0; x--) { i = y * W2 + x; if (!D[i]) continue;
        var m2 = x < W2 - 1 ? D[i + 1] + 1 : 0; if (y < H2 - 1) { m2 = Math.min(m2, D[i + W2] + 1); if (x < W2 - 1) m2 = Math.min(m2, D[i + W2 + 1] + 1.41); if (x) m2 = Math.min(m2, D[i + W2 - 1] + 1.41); } else m2 = 0; if (x === W2 - 1) m2 = 0; D[i] = Math.min(D[i], m2); }
      var c = document.createElement('canvas'); c.width = W2; c.height = H2; var g = c.getContext('2d'), id = g.createImageData(W2, H2), band = Math.max(3, Math.max(W2, H2) * .055);
      for (i = 0; i < N2; i++) { var al = a[i * 4 + 3] / 255; if (!al) continue; var e = Math.pow(1 - Math.min(1, D[i] / band), 1.6);
        id.data[i * 4] = id.data[i * 4 + 1] = id.data[i * 4 + 2] = 255; id.data[i * 4 + 3] = Math.round(255 * al * e); }
      g.putImageData(id, 0, 0); R.ed = c; return c;
    }
    var SCR = document.createElement('canvas'), SG = SCR.getContext('2d'), SCR2 = document.createElement('canvas'), SG2 = SCR2.getContext('2d');
    function drawLit(R, p, L, hd, a, far) { // the render lit by the scene: graded, exposed for where it is, sun-side light and far-side shadow, the haze and a light wrap from what lies behind it
      var ps = rendPose(hd), sz = shipPx(L), img = rendGrade(R), sc = sz / Math.max(img.width, img.height), w = img.width * sc, h = img.height * sc;
      var S = Math.ceil(Math.hypot(w, h)) + 8, c2 = S / 2, kd = bdpr || 1, Sd = Math.ceil(S * kd);
      if (SCR.width < Sd) { SCR.width = SCR.height = Sd; SCR2.width = SCR2.height = Sd; }
      var pc = toPic(p[0], p[1]), bg = bgAt(pc[0], pc[1]), sn = A.sun ? SP(A.sun[0], A.sun[1]) : [p[0] - W, p[1] - H],
          lx = sn[0] - p[0], ly = sn[1] - p[1], ll = Math.hypot(lx, ly) || 1, sunc = A.sun ? A.sun[2] : '205,225,255';
      lx /= ll; ly /= ll;
      function pose(g2, ox, oy) { g2.setTransform(kd, 0, 0, kd, (c2 + (ox || 0)) * kd, (c2 + (oy || 0)) * kd); g2.rotate(ps.rot); if (ps.mir) g2.scale(-1, 1); }
      // the hull, graded
      SG.setTransform(1, 0, 0, 1, 0, 0); SG.globalCompositeOperation = 'source-over'; SG.globalAlpha = 1; SG.clearRect(0, 0, Sd, Sd);
      pose(SG); SG.drawImage(img, -w / 2, -h / 2, w, h);
      SG.setTransform(kd, 0, 0, kd, 0, 0); SG.globalCompositeOperation = 'source-atop';
      // lit on the side that faces the sun, in shadow on the other
      var gr = SG.createLinearGradient(c2 + lx * sz * .5, c2 + ly * sz * .5, c2 - lx * sz * .5, c2 - ly * sz * .5);
      gr.addColorStop(0, 'rgba(' + sunc + ',.12)'); gr.addColorStop(.4, 'rgba(0,0,0,0)'); gr.addColorStop(1, 'rgba(0,0,0,.34)');
      SG.fillStyle = gr; SG.fillRect(0, 0, S, S);
      // exposed for where it is: in a dark part of the picture a hull is dark too
      var bc = bg.split(',').map(Number), lum = bc[0] * .3 + bc[1] * .59 + bc[2] * .11, dk = Math.max(0, Math.min(.32, .34 - lum / 255 * .7));
      if (dk > .01) { SG.fillStyle = 'rgba(0,0,0,' + dk.toFixed(3) + ')'; SG.fillRect(0, 0, S, S); }
      // a little haze of distance, in the colour of what lies behind it
      SG.globalAlpha = Math.min(.4, (far || 0) + .05 + .13 * Math.max(0, 1 - sz / (LW * 60))); SG.fillStyle = 'rgb(' + bg + ')'; SG.fillRect(0, 0, S, S);
      SG.globalAlpha = 1;
      // light wrap: the backdrop's light creeps over the hull's edges, so it sits in the picture instead of on top of it
      var bl = bc.map(function (v) { return Math.min(255, Math.round(v * 1.15 + 6)); }).join(',');
      SG2.setTransform(1, 0, 0, 1, 0, 0); SG2.globalCompositeOperation = 'source-over'; SG2.globalAlpha = 1; SG2.clearRect(0, 0, Sd, Sd);
      pose(SG2); SG2.drawImage(rendEdge(R), -w / 2, -h / 2, w, h);
      SG2.setTransform(1, 0, 0, 1, 0, 0); SG2.globalCompositeOperation = 'source-in'; SG2.fillStyle = 'rgb(' + bl + ')'; SG2.fillRect(0, 0, Sd, Sd); SG2.globalCompositeOperation = 'source-over';
      SG.setTransform(1, 0, 0, 1, 0, 0); SG.globalCompositeOperation = 'source-atop'; SG.globalAlpha = .6; SG.drawImage(SCR2, 0, 0); SG.globalAlpha = 1;
      SG.globalCompositeOperation = 'source-over';
      gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = a; gb.drawImage(SCR, 0, 0, Sd, Sd, p[0] - c2, p[1] - c2, S, S);
      return ps;
    }
    function drawRend(img, L, hd, a, mir, R) { // at the current origin: the render in its pose; R given = graded toward the scene's light. Returns the pose.
      var ps = rendPose(hd, mir), sz = shipPx(L), sc = sz / Math.max(img.width, img.height), w = img.width * sc, h = img.height * sc;
      gb.save(); gb.rotate(ps.rot); if (ps.mir) gb.scale(-1, 1);
      gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = a; gb.drawImage(img, -w / 2, -h / 2, w, h);
      if (R) { gb.globalCompositeOperation = 'source-atop'; gb.globalAlpha = a * (.2 + .2 * Math.max(0, 1 - sz / (LW * 60))); gb.drawImage(rendTint(R), -w / 2, -h / 2, w, h); }
      gb.restore(); gb.globalCompositeOperation = 'lighter';
      return ps;
    }
    var FONT = 'sans-serif'; try { FONT = getComputedStyle(document.body).fontFamily || FONT; } catch (e) {}
    var TANK = (BAT && BAT.tank) || 'shield', OWNSH = (BAT && BAT.shield) || '120,200,255', FOESH = (BAT && BAT.foeShield) || '165,205,255';
    var FENG = (BAT && BAT.foeEngine) || '255,150,90', REP = (BAT && BAT.reps) || null, repAt = {}, repIdle = 5000 + Math.random() * 4000;
    var FAM = { beam: 'laser', pulse: 'laser', dlaser: 'laser', ramp: 'laser', rail: 'kinetic', bolt: 'plasma', auto: 'flak', shell: 'flak', missile: 'missile', bomb: 'missile', arc: 'arc', lance: 'lance' };
    var DMG = { beam: .02, pulse: .025, dlaser: .015, ramp: .018, rail: .065, bolt: .028, auto: .016, shell: .09, missile: .075, bomb: .3, arc: .09, lance: .8 };
    if (BAT) BAT.groups.forEach(function (gr) { groups.push({ c: gr, next: 800 + Math.random() * 2500, dr: gr.w === 'drones' ? [] : null, st: 'dock', bub: gr.w === 'bubble', at: gr.at }); });
    var ASP = A.w / A.h; // picture aspect: keeps speeds and sizes round, not stretched
    /* where the faction's own ships are (hostiles keep clear of them), and which side the enemy comes from */
    var FRIENDS = [], FOEX = .5;
    if (BAT) {
      if (BAT.reps) FRIENDS = FRIENDS.concat(BAT.reps.at);
      BAT.groups.forEach(function (gr) { if (!gr.hit && gr.from && !gr.fixed) FRIENDS = FRIENDS.concat(gr.from); });
      if (BAT.foe.length) FOEX = BAT.foe.reduce(function (s, p) { return s + (p.p || p)[0]; }, 0) / BAT.foe.length;
      else if (BAT.foeSide !== undefined) FOEX = BAT.foeSide;
    }
    function pick(list) { return list[Math.floor(Math.random() * list.length)]; }
    function jit(p, r) { return [p[0] + (Math.random() - .5) * r, p[1] + (Math.random() - .5) * r * ASP]; }
    function between(a, b) { return a + Math.random() * (b - a); }
    function SP(u, v) { return [camLeft + camX + camZ * u * BW, camY + camZ * v * BH]; } // picture -> window px
    function PX() { return camZ * BW; }                                                       // one picture width in px
    function spr(col) {
      if (sprites[col]) return sprites[col];
      var c = document.createElement('canvas'), n = c.getContext('2d'), gr;
      c.width = c.height = 64; gr = n.createRadialGradient(32, 32, 0, 32, 32, 32);
      gr.addColorStop(0, 'rgba(' + col + ',1)'); gr.addColorStop(.3, 'rgba(' + col + ',.45)'); gr.addColorStop(1, 'rgba(' + col + ',0)');
      n.fillStyle = gr; n.fillRect(0, 0, 64, 64);
      return (sprites[col] = c);
    }
    function blob(x, y, r, col, a) { if (a <= .01 || r <= .2) return; gb.globalAlpha = Math.min(1, a); gb.drawImage(spr(col), x - r, y - r, r * 2, r * 2); }
    function line(p0, p1, w, col, a) { gb.globalAlpha = Math.min(1, a); gb.strokeStyle = 'rgb(' + col + ')'; gb.lineWidth = w; gb.beginPath(); gb.moveTo(p0[0], p0[1]); gb.lineTo(p1[0], p1[1]); gb.stroke(); }
    function part(o) { if (parts.length < (lite ? 160 : 560)) parts.push(o); }
    function sparks(p, n, col, sp0) {
      for (var i = 0; i < n; i++) { var a = Math.random() * 6.283, v = (sp0 || .00012) * (.4 + Math.random());
        part({ k: 'spark', x: p[0], y: p[1], vx: Math.cos(a) * v, vy: Math.sin(a) * v * ASP, age: 0, life: 300 + Math.random() * 400, col: col }); }
    }
    function boom(p, size, col) {
      part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 380, s: size, col: '255,245,225' });
      part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 650, s: size * 1.8, col: col });
      part({ k: 'ring', x: p[0], y: p[1], age: 0, life: 700, s: size * 2.4, col: col, a: .28 });
      sparks(p, lite ? 5 : 12, col, .00018 * size / .012);
      for (var i = 0; i < 3; i++) part({ k: 'smoke', x: p[0] + (Math.random() - .5) * size, y: p[1] + (Math.random() - .5) * size * ASP, vx: (Math.random() - .5) * .000008, vy: -.000006, age: 0, life: 1800 + Math.random() * 900, s: size * (1.5 + Math.random()), col: '120,115,110' });
    }

    /* a ship's death, the way EVE stages it: a flash that lights up everything near it, a white-hot core, a fireball
       rolling out in layers (white, gold, orange, deep red), a fast thin shockwave, on a big hull a lens streak across
       the view, burning debris flung out trailing fire, then smoke. blue = the rarer blue explosion. */
    function bigBoom(p, size, blue, big) {
      var C = blue ? ['230,245,255', '150,200,255', '90,140,255', '60,90,200'] : ['255,250,235', '255,215,140', '255,140,60', '170,60,30'];
      part({ k: 'light', x: p[0], y: p[1], age: 0, life: 900, s: size * (big ? 9 : 6), col: C[1] });
      part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 320, s: size * 1.2, col: C[0] });
      part({ k: 'fireball', x: p[0], y: p[1], age: 0, life: big ? 1700 : 1300, s: size * (big ? 1.5 : 1.15), col: C, seed: 1 + Math.floor(Math.random() * 1e6) });
      part({ k: 'ring', x: p[0], y: p[1], age: 0, life: 650, s: size * 3.2, col: C[1], a: .22 });
      part({ k: 'ring', x: p[0], y: p[1], age: 0, life: 1100, s: size * 5.5, col: C[2], a: .1 });
      if (big) part({ k: 'streak', x: p[0], y: p[1], age: 0, life: 650, s: size * 12, col: C[1] });
      for (var i = 0; i < (lite ? 4 : big ? 10 : 7); i++) { var a = Math.random() * 6.283, v = (.00003 + Math.random() * .00006) * size / .02;
        part({ k: 'debris', x: p[0], y: p[1], vx: Math.cos(a) * v, vy: Math.sin(a) * v * ASP, age: 0, life: 1400 + Math.random() * 1400, col: C[2], hot: C[1] }); }
      sparks(p, lite ? 6 : 16, C[1], .00022 * size / .012);
      for (i = 0; i < 4; i++) part({ k: 'smoke', x: p[0] + (Math.random() - .5) * size, y: p[1] + (Math.random() - .5) * size * ASP, vx: (Math.random() - .5) * .000008, vy: -.000005, age: 0, life: 2600 + Math.random() * 1200, s: size * (1.8 + Math.random()), col: '105,98,95' });
    }

    /* a missile's warhead going off, as EVE draws each type: Inferno (thermal) a white-orange fireball billowing into
       flame; Scourge (kinetic) a white flash and spikes of shrapnel smoke; Mjolnir (EM) a blue-white burst, pale blue cloud
       and crackling lightning; Nova (explosive) a golden fireball with orange tendrils curling out */
    function warhead(p, size, kind) {
      var C = { inferno: ['255,235,200', '255,140,50', '120,85,65'], scourge: ['240,245,255', '215,220,232', '150,150,158'], mjolnir: ['230,240,255', '140,180,255', '170,200,255'], nova: ['255,240,190', '255,175,70', '140,100,60'] }[kind] || ['255,235,200', '255,140,50', '120,85,65'];
      part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 260, s: size * 1.15, col: C[0] });
      part({ k: 'wh', x: p[0], y: p[1], age: 0, life: 700 + size * 25000, s: size, kind: kind, col: C, seed: 1 + Math.floor(Math.random() * 1e6) });
      if (kind !== 'mjolnir') part({ k: 'smoke', x: p[0], y: p[1], vx: 0, vy: -.000003, age: 0, life: 1600, s: size * 1.5, col: C[2] });
    }
    /* a jump drive or a bridge (EVE: a grey iris opens round the ship, a sphere of blue light swells, then it stretches
       into a streak and is gone; an arrival is the same, backwards). Capital drives are warm orange instead of blue. */
    function jumpFx(p, L, out, warm, dir) { part({ k: 'jump', x: p[0], y: p[1], age: 0, life: out ? 1400 : 1300, L: L, out: out, warm: !!warm, dir: dir === undefined ? -1.15 + (Math.random() - .5) * .6 : dir }); }

    /* --- what a hit looks like: on shields, a ripple facing the shooter; on armour, the weapon's own damage --- */
    function impact(p, w, layer, from, c, shc, z) {
      z = z || 1; var fam = FAM[w] || 'flak', col = c.col, i;
      if (layer === 'shield') {
        var a = Math.atan2((from[1] - p[1]) / ASP, from[0] - p[0]);
        part({ k: 'shield', x: p[0], y: p[1], age: 0, life: 480, s: .04 * z, a: a, col: shc });
        part({ k: 'flash', x: p[0] + Math.cos(a) * .03 * z, y: p[1] + Math.sin(a) * .03 * z * ASP, age: 0, life: 200, s: .008 * z, col: (fam === 'laser' || fam === 'plasma' || fam === 'arc') ? col : shc });
        if (fam === 'missile' || fam === 'lance' || w === 'shell') part({ k: 'shell', x: p[0], y: p[1], age: 0, life: 560, s: .045 * z, col: shc });
        return;
      }
      if (fam === 'laser') { // EM/thermal: the beam melts a glowing spot into the plating; molten drops spray off
        part({ k: 'burn', x: p[0] + (Math.random() - .5) * .006, y: p[1] + (Math.random() - .5) * .006 * ASP, age: 0, life: 1700, s: .006 * z, col: col });
        sparks(p, lite ? 1 : 3, '255,200,120', .00006);
      } else if (fam === 'kinetic') { // railgun slug: a hard white flash, fast sparks, chips of hull tumbling away
        part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 180, s: .01 * z, col: '235,245,255' });
        sparks(p, lite ? 3 : 7, '220,235,255', .00022);
        for (i = 0; i < (lite ? 1 : 3); i++) { var a1 = Math.random() * 6.283, v1 = .00004 + Math.random() * .00006;
          part({ k: 'chip', x: p[0], y: p[1], vx: Math.cos(a1) * v1, vy: Math.sin(a1) * v1 * ASP, age: 0, life: 1300 + Math.random() * 700, r: Math.random() * 6, vr: (Math.random() - .5) * .02, col: '205,212,225' }); }
      } else if (fam === 'plasma') { // blaster plasma: a splash ring and droplets in the bolt's colour
        part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 260, s: .011 * z, col: col });
        part({ k: 'ring', x: p[0], y: p[1], age: 0, life: 380, s: .016 * z, col: col });
        sparks(p, lite ? 2 : 5, col, .00011);
      } else if (fam === 'flak') { // projectiles: a burst of flame and shrapnel, a puff of smoke (shells already exploded)
        if (w !== 'shell') part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 240, s: .009 * z, col: '255,200,130' });
        sparks(p, lite ? 2 : 4, '255,190,110');
        if (Math.random() < .4) part({ k: 'smoke', x: p[0], y: p[1], vx: (Math.random() - .5) * .000006, vy: -.000004, age: 0, life: 1200, s: .008 * z, col: '130,120,110' });
      } else if (fam === 'missile') { // the warhead has already gone off: scorch left on the plating
        part({ k: 'burn', x: p[0], y: p[1], age: 0, life: 1200, s: .007 * z, col: '255,150,80' });
      } else if (fam === 'arc') { // vorton lightning: crackles crawl over the hull
        part({ k: 'crawl', x: p[0], y: p[1], age: 0, life: 560, s: .02 * z, col: col, at: -1e9 });
        part({ k: 'flash', x: p[0], y: p[1], age: 0, life: 200, s: .01 * z, col: c.core || '235,248,255' });
      } else if (fam === 'lance') boom(p, .03 * z, col);
    }

    /* --- hostiles --- */
    function face(p) { // hostiles point at the faction's fleet
      var c = FRIENDS.length ? FRIENDS.reduce(function (s, q) { return [s[0] + q[0] / FRIENDS.length, s[1] + q[1] / FRIENDS.length]; }, [0, 0]) : [.5, .5];
      return Math.atan2((c[1] - p[1]) / ASP, c[0] - p[0]) + (Math.random() - .5) * .5;
    }
    var FOES = (BAT && BAT.foes) || null;
    function foeType() { return FOES ? pick(FOES) : null; }
    function hostile(p, margin, t, ty) {
      return { p: p, sh: 1, ar: 1, alive: true, margin: margin, art: !margin && !!(BAT && BAT.foeShips), born: t, hitAt: -1e9, lockAt: -1e9, lock0: 0,
               size: margin ? (ty ? 1 : .75 + Math.random() * .5) : 1, hd: face(p), bob: Math.random() * 6.283, smk: 0, t: ty || null,
               next: t + 1500 + Math.random() * 2500, lnext: t + 3000, warp: null, tried: false, pointAt: -1e9 };
    }
    function fp(q) { return q.p || q; }
    if (BAT) BAT.foe.forEach(function (q) { hostiles.push(hostile(fp(q).slice(), false, -1e9, q.name ? q : null)); });
    var HM = BAT ? (BAT.margin === undefined ? 4 : BAT.margin) : 0, madeMargin = false;
    function live(h, t) { return h.alive && !h.dying && t - h.born > 700; }
    /* the fleet focuses fire like a real one: a primary is called, most guns and drones go on it until it dies
       (or, for a ship that is part of the picture, until its armour breaks), then the next one is called */
    var primary = null;
    function target(t, prefer) {
      var L = hostiles.filter(function (h) { return live(h, t) && onScreen(h.p); });
      if (!L.length) L = hostiles.filter(function (h) { return live(h, t); });
      if (!L.length) return null;
      if (prefer) { var P = L.filter(function (h) { return h.t && h.t.cls === prefer; }); if (P.length) return pick(P); }
      var M = L.filter(function (h) { return h.margin; });
      if (!primary || !primary.alive || L.indexOf(primary) < 0) { primary = (M.length && Math.random() < .8) ? pick(M) : pick(L); if (primary.t && !primary.art) note('Primary: ' + primary.t.name, '255,205,120'); }
      if (Math.random() < .72) return primary;
      return (M.length && Math.random() < .65) ? pick(M) : pick(L);
    }
    function nearest(p, not, t) {
      var best = null, bd = .35;
      hostiles.forEach(function (h) { if (!live(h, t) || not.indexOf(h) >= 0) return; var d = Math.hypot(h.p[0] - p[0], (h.p[1] - p[1]) / ASP); if (d < bd) { bd = d; best = h; } });
      return best;
    }
    function lock(h, t) { if (!h) return; if (t - h.lockAt > 7000) h.lock0 = t; h.lockAt = t; }
    function marginShips(t) {
      madeMargin = true;
      for (var i = 0; i < HM; i++) { var mp = openPoint(t); if (mp) hostiles.push(hostile(mp, true, t + 400 + i * 1300, foeType())); }
    }
    function respawn(h, t) {
      if (h.margin) { var mp = openPoint(t); if (mp) { h.p = mp; h.hd = face(mp); } if (h.t) h.t = foeType(); }
      h.sh = 1; h.ar = 1; h.alive = true; h.dying = 0; h.born = t; h.hitAt = -1e9; h.warp = null; h.tried = false; h.next = t + 1500 + Math.random() * 2000;
    }
    function capsuleer(ty) { return !!ty && (!!ty.pod || /fleet|target/i.test(ty.who || '')); } // a player ship: it has a pod
    function kill(h, t) {
      if (h.dying) return;
      var s = h.margin ? .02 * h.size : .028, p = h.p.slice(), ty = h.t;
      if (h === primary) primary = null;
      if (h.art) { // a ship that is part of the picture can't vanish: it takes the blast and fights on
        boom(p, s, '255,170,90'); later.push({ t: t + 240, f: function () { boom(jit(p, .02), s * .55, '255,210,140'); } });
        h.sh = .5; h.ar = 1; return;
      }
      /* as in EVE: the hull breaks up in stages (small blasts burst along it), then the final explosion, now and then a
         blue one on a big hull; what is left is a wreck, and a capsuleer's pod ejects and tries to warp off */
      h.dying = t;
      var Lf = (ty ? CLS[ty.cls || 'cruiser'] * (ty.scale || SCALE) : 24 * h.size) / 1700, big = !!ty && /bs|cap|super/.test(ty.cls || ''), n = big ? 4 : 2, st = big ? 260 : 210;
      for (var i = 0; i < n; i++) later.push({ t: t + 120 + i * st, f: function () {
        if (!h.dying) return;
        var u = (Math.random() - .5) * .8, q = [h.p[0] + Math.cos(h.hd) * u * Lf, h.p[1] + Math.sin(h.hd) * u * Lf * ASP];
        part({ k: 'flash', x: q[0], y: q[1], age: 0, life: 300, s: s * .35, col: '255,235,200' }); part({ k: 'flash', x: q[0], y: q[1], age: 0, life: 560, s: s * .65, col: '255,150,70' });
        sparks(q, lite ? 2 : 5, '255,180,100', .00012);
        part({ k: 'smoke', x: q[0], y: q[1], vx: 0, vy: -.000004, age: 0, life: 1500, s: s * .8, col: '120,110,105' });
      } });
      later.push({ t: t + 150 + n * st, f: function (tt) {
        if (!h.dying) return;
        var q = h.p.slice(), blue = big && Math.random() < .12;
        bigBoom(q, s * (big ? 1.3 : 1), blue, big);
        later.push({ t: tt + 220, f: function () { boom(jit(q, .015), s * .5, blue ? '190,225,255' : '255,200,130'); } });
        var wk = { k: 'wreck', x: q[0], y: q[1], age: 0, life: 9500, hd: h.hd, race: ty ? ty.race : 'generic', nm: ty ? ty.name : null, L: Lf, vx: (Math.random() - .5) * .0000012, vy: (Math.random() - .5) * .0000012 };
        part(wk); salvage(wk, tt);
        for (var j = 0; j < (lite ? 5 : 12); j++) { var a = Math.random() * 6.283, v = .000003 + Math.random() * .000008;
          part({ k: 'ember', x: q[0], y: q[1], vx: Math.cos(a) * v, vy: Math.sin(a) * v * ASP, age: 0, life: 3000 + Math.random() * 4000, col: Math.random() < .55 ? '255,150,70' : '190,185,180' }); }
        if (A.maw) later.push({ t: tt + 600, f: function () { part({ k: 'harvest', x: q[0], y: q[1], age: 0, life: 2800, to: A.maw }); } }); // Blood Raiders: the crew's blood is harvested
        if (ty) note(ty.name + ' destroyed', '255,135,115');
        if (capsuleer(ty)) pod(q, tt);
        h.alive = false; h.dying = 0;
        if (!h.victim) later.push({ t: tt + 5500 + Math.random() * 5000, f: function (t2) { respawn(h, t2); } });
      } });
    }
    /* BAT.salvage: the faction cleans up the field. A while after a wreck forms, the nearest of its ships in reach locks it
       with a tractor beam (a bright cyan cone, widest at the wreck, light streaming along it) and hauls it in; then a
       salvager (a thin white beam with bright segments, sparks where it cuts) strips it and the wreck is gone. */
    function salvage(wk, t) {
      var S = BAT.salvage; if (!S || Math.random() > (S.p || .65)) return;
      later.push({ t: t + 1400, f: function (tt) {
        var L = seen(S.from || OWNPTS || FRIENDS || []), best = null, bd = S.range || .85;
        L.forEach(function (q) { var d = dist(q, [wk.x, wk.y]); if (d < bd) { bd = d; best = q; } });
        if (!best || wk.age > wk.life - 4000) return;
        var dx = best[0] - wk.x, dy = best[1] - wk.y, sp = .55 / 3600;
        wk.vx = dx * sp; wk.vy = dy * sp;
        shots.push({ w: 'tractor', p0: best, p1: [wk.x, wk.y], wk: wk, t0: tt, dur: 3600, sw: Math.random() * 9, tick: 0 });
        later.push({ t: tt + 3600, f: function (t2) {
          wk.vx = 0; wk.vy = 0;
          shots.push({ w: 'salvage', p0: best, p1: [wk.x, wk.y], wk: wk, t0: t2, dur: 1900, sw: 0, tick: 0 });
          later.push({ t: t2 + 1900, f: function () { wk.age = Math.max(wk.age, wk.life - 700); note('Wreck salvaged', '170,220,255'); } });
        } });
      } });
    }
    function pod(q, t) { // the capsule: ejects from the wreck, aligns away and warps off, unless someone is quicker
      var a = face(q) + Math.PI, k = BAT.podKill !== undefined ? BAT.podKill : .3;
      later.push({ t: t + 250, f: function () { part({ k: 'pod', x: q[0], y: q[1], vx: Math.cos(a) * .000024, vy: Math.sin(a) * .000024 * ASP, a: a, age: 0, life: 1900, dies: Math.random() < k }); note('Capsule ejected', '255,215,150'); } });
    }
    function damage(h, amt, s, t, z) {
      if (!h || !h.alive || h.dying) return;
      z = (h.margin ? .75 * h.size : 1) * (z || 1);
      h.hitAt = t; lock(h, t);
      if (h.sh > 0) { h.sh -= amt; impact(s.p1, s.w, 'shield', s.p0, s.c, FOESH, z); }
      else { h.ar -= amt; impact(s.p1, s.w, 'armor', s.p0, s.c, null, z); if (h.ar <= 0) kill(h, t); }
    }
    function ownHit(s, t, z) { // the faction's own ship takes a hit: shield or armour, then its repairer cycles
      impact(s.p1, s.w, TANK === 'shield' ? 'shield' : 'armor', s.p0, s.c, s.c.shield || OWNSH, z || 1);
      scheduleRep(s.p1, t);
    }
    function land(s, t) {
      if (s.own) { if (s.ally && s.ally.alive) allyHit(s.ally, s, t); else ownHit(s, t, s.c.small ? .6 : 1); }
      else if (s.foe) damage(s.foe, s.c.dmg || DMG[s.w] || .02, s, t, s.c.small ? .6 : 1);
    }
    function tick(s, age, t, every, k) { // beams do damage for as long as they hold; a beam on a ship that just died lets go
      if (age - s.tick < (s.own ? every * 1.6 : every)) return;
      s.tick = age;
      if (s.own) { if (s.ally && s.ally.alive) allyHit(s.ally, s, t); else ownHit(s, t, s.c.small ? .6 : 1); }
      else if (s.foe) { if (!s.foe.alive || s.foe.dying) { s.dur = Math.min(s.dur, age + 160); return; } damage(s.foe, (s.c.dmg || DMG[s.w] || .015) * (k || 1), s, t, s.c.small ? .6 : 1); }
    }

    /* --- repairs --- */
    function repNear(p) {
      if (!REP) return null; var best = null, bd = .14;
      REP.at.forEach(function (q) { var d = Math.hypot(q[0] - p[0], (q[1] - p[1]) / ASP); if (d < bd) { bd = d; best = q; } });
      return best;
    }
    function scheduleRep(p, t) {
      var q = repNear(p); if (!q) return;
      var k = q[0] + ',' + q[1]; if ((repAt[k] || -1e9) > t) return;
      repAt[k] = t + 2600;
      later.push({ t: t + 450 + Math.random() * 600, f: function (tt) { repCycle(q, tt); } });
    }
    function repCycle(q, t, kind, col, z) {
      kind = kind || (REP && REP.kind) || TANK; col = col || (REP && REP.col) || OWNSH; z = (z || 1) * (q[2] || 1);
      if (kind === 'shield') { // shield booster: the shell brightens and draws in; light flows inward
        part({ k: 'boost', x: q[0], y: q[1], age: 0, life: 950, s: .035 * z, col: col });
        for (var i = 0; i < (lite ? 3 : 6); i++) { var a = Math.random() * 6.283, R = .04 * z;
          part({ k: 'spark', x: q[0] + Math.cos(a) * R, y: q[1] + Math.sin(a) * R * ASP, vx: -Math.cos(a) * R / 700, vy: -Math.sin(a) * R * ASP / 700, age: 0, life: 650, col: col }); }
      } else { // armour repairer: nanite sparkle crawling over the plating, a warm glow under it
        var pts = [];
        for (var j = 0; j < (lite ? 4 : 7); j++) pts.push([(Math.random() - .5) * .032 * z, (Math.random() - .5) * .02 * z, Math.random() * 6.283]);
        part({ k: 'nanite', x: q[0], y: q[1], age: 0, life: 1900, s: .024 * z, col: col, pts: pts });
      }
    }

    /* --- drones and fighters --- */
    function launch(gr, t) {
      var c = gr.c, bay = pick(seen(c.bay)), n = Math.max(2, Math.round(c.n * (lite ? .6 : 1))), st = c.stay || [24000, 40000];
      gr.tgt = c.mine ? null : target(t);
      if (!c.mine && !gr.tgt) { gr.next = t + 2000; return; } // nothing to fight yet
      gr.st = 'out'; gr.until = t + between(st[0], st[1]); gr.dr = []; lock(gr.tgt, t);
      var hd0 = gr.tgt ? Math.atan2((gr.tgt.p[1] - bay[1]) / ASP, gr.tgt.p[0] - bay[0]) : 0;
      for (var i = 0; i < n; i++) gr.dr.push({ x: bay[0], y: bay[1], px: bay[0], py: bay[1], go: t + i * (c.fighter ? 240 : 160), a: Math.random() * 6.283, hd: hd0,
        sp: .0011 + Math.random() * .0011, rx: c.r * (.6 + Math.random() * .6), ry: c.r * (.3 + Math.random() * .4), tilt: Math.random() * 3,
        next: t + 900 + Math.random() * 1500, bay: bay, haul: false, gone: false, load: 0, hold: c.mine ? between(c.hold[0], c.hold[1]) : 0 });
    }
    function drones(gr, t, dt) {
      var c = gr.c, i, d, all = true, lw = LW;
      if (gr.st === 'dock') { if (t >= gr.next) launch(gr, t); if (gr.st === 'dock') return; }
      if (gr.st === 'out') {
        if (!c.mine && (!gr.tgt || !gr.tgt.alive)) { gr.tgt = target(t); lock(gr.tgt, t); if (!gr.tgt) gr.st = 'home'; } // target dead: on to the next
        if (t > gr.until) gr.st = 'home';                                                                                    // recalled
      }
      var ctr = c.mine ? c.at : (gr.tgt && gr.tgt.p), spd = (c.speed || .00016) * (c.fighter ? 1.6 : 1), tagged = false;
      for (i = 0; i < gr.dr.length; i++) {
        d = gr.dr[i]; if (d.gone) continue; all = false; if (t < d.go) continue;
        var back = gr.st === 'home' || d.haul || !ctr, des;
        d.a += d.sp * dt;
        if (back) des = d.bay;
        else { // orbit the target; fighters fly long flat passes straight through it
          var ex = Math.cos(d.a) * d.rx * (c.fighter ? 2.6 : 1), ey = Math.sin(d.a) * d.ry * (c.fighter ? .3 : 1), ct = Math.cos(d.tilt), st = Math.sin(d.tilt);
          des = [ctr[0] + ex * ct - ey * st, ctr[1] + (ex * st + ey * ct) * ASP];
        }
        var dx = des[0] - d.x, dy = (des[1] - d.y) / ASP, dist = Math.hypot(dx, dy), step = Math.min(dist, spd * dt);
        d.px = d.x; d.py = d.y;
        if (dist > 1e-7) { d.x += dx / dist * step; d.y += dy / dist * step * ASP; }
        if (back && dist < .007) {
          if (d.haul && gr.st !== 'home' && ctr) { d.haul = false; d.load = 0; d.next = t + 700; part({ k: 'flash', x: d.x, y: d.y, age: 0, life: 420, s: .008, col: c.dust || c.col }); } // hold emptied: back to the rock
          else { d.gone = true; part({ k: 'flash', x: d.x, y: d.y, age: 0, life: 260, s: .006, col: c.col }); continue; }                                         // scooped back into the bay
        }
        var close = !back && ctr && Math.hypot(ctr[0] - d.x, (ctr[1] - d.y) / ASP) < c.r * (c.fighter ? 3 : 1.8);
        if (close && t > d.next) { d.next = t + between(c.rof[0], c.rof[1]); droneFire(d, gr, t); }
        if (c.mine && close) { d.load += dt; if (d.load > d.hold) d.haul = true; }
        /* a drone: a bright point with a short engine trail; fighters are larger. Craft given a hull (c.glyph: fighters,
           Jove frigates, Drifter lancers) are drawn as small ships pointing the way they fly, the first one labelled */
        var p = SP(d.x, d.y), k = Math.max(1, dt), tl = SP(d.x - (d.x - d.px) / k * 120, d.y - (d.y - d.py) / k * 120), big = c.fighter ? 1.5 : 1;
        if (c.glyph) {
          var vx = (d.x - d.px) / k, vy = (d.y - d.py) / k / ASP;
          if (Math.abs(vx) + Math.abs(vy) > 1e-8) d.hd = turn(d.hd, Math.atan2(vy, vx), dt * .006);
          var GL = LW * CLS[c.glyph.cls || 'frigate'];
          line(tl, p, lw * 1.2, c.col, .35);
          drawShip(p, GL, d.hd, c.glyph.race, 1, c.col, t);
          if (!tagged && W > 700) { tagged = true; label(p, GL * .6, c.glyph.name, c.glyph.who, OWNLBL, .5); }
          continue;
        }
        gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = .55; gb.fillStyle = 'rgb(10,12,16)';
        gb.beginPath(); gb.arc(p[0], p[1], lw * 2.4 * big, 0, 6.283); gb.fill(); gb.globalCompositeOperation = 'lighter';
        line(tl, p, lw * 1.4 * big, c.col, .6);
        blob(p[0], p[1], lw * 4 * big, c.col, 1); blob(p[0], p[1], lw * 1.4 * big, '255,255,255', 1);
      }
      if (gr.st === 'home' && all) { gr.st = 'dock'; gr.next = t + between(4500, 9000); }
    }
    function droneFire(d, gr, t) {
      var c = gr.c, h = c.mine ? null : gr.tgt, to = c.mine ? jit(c.at, .012) : (h && h.alive ? jit(h.p, .006) : null), i;
      if (!to) return;
      var from = [d.x, d.y], g = c.gun.join ? pick(c.gun) : c.gun, m = { col: c.col, core: c.core || '255,255,255', width: c.fighter ? .85 : .6, small: true, dmg: c.dmg || .02, dust: c.dust, smoke: '170,170,180', crit: c.crit };
      if (g === 'web' || g === 'point') { if (h) shots.push({ w: g, p0: from, p1: to, t0: t, dur: between(1800, 2600), c: { col: g === 'web' ? (c.webCol || '205,170,255') : (c.pointCol || '255,120,90') }, foe: h, sw: 0, tick: 0, src: d }); return; }
      if (g === 'bomb') { shots.push({ w: 'bomb', p0: from, p1: to, t0: t, dur: between(1200, 1600), c: { col: c.bombCol || c.col, dmg: c.dmg ? c.dmg * 4 : .2 }, foe: h, own: false }); return; }
      if (g === 'laser') shots.push({ w: 'dlaser', p0: from, p1: to, t0: t, dur: 300, c: m, foe: h, sw: Math.random() * 6, tick: 0, src: d });
      else if (g === 'ramp') shots.push({ w: 'ramp', p0: from, p1: to, t0: t, dur: 1000, c: m, foe: h, sw: Math.random() * 6, tick: 0, src: d });
      else if (g === 'mine') shots.push({ w: 'mine', p0: from, p1: to, t0: t, dur: 1100, c: m, sw: 0, tick: 0, src: d });
      else if (g === 'bolt') for (i = 0; i < 2; i++) shots.push({ w: 'bolt', p0: from, p1: jit(to, .004), t0: t + i * 90, dur: 200, c: m, foe: h });
      else if (g === 'auto') for (i = 0; i < 3; i++) shots.push({ w: 'auto', p0: from, p1: jit(to, .008), t0: t + i * 60, dur: 210, c: m, foe: i ? null : h });
      else if (g === 'rail') shots.push({ w: 'rail', p0: from, p1: to, t0: t, dur: 170, c: m, foe: h });
      else if (g === 'missile') for (i = 0; i < 2; i++) shots.push({ w: 'missile', p0: jit(from, .004), p1: jit(to, .008), t0: t + i * 140, dur: between(650, 950), c: m, bend: (Math.random() - .5) * .4, puff: 0, foe: h });
      else if (g === 'arc') shots.push({ w: 'arc', pts: [from, to], p0: from, p1: to, t0: t, dur: 260, c: m, at: -1, foes: [h] });
    }

    /* Keep the fighting where it can be seen: guns that are on screen, and targets in the open margins
       beside the page content (the middle is behind the panels). */
    var gut = { l: 0, r: 0, at: -1e9 };
    function gutters(t) { // the open space beside the page: outside the union of main's boxes
      if (t - gut.at < 2000) return gut;
      var m = document.querySelector('main'), l = W, r = 0;
      if (m) for (var i = 0; i < m.children.length; i++) { var b = m.children[i].getBoundingClientRect(); if (b.width > 0 && b.height > 0) { l = Math.min(l, b.left); r = Math.max(r, b.right); } }
      gut = { l: r > l ? Math.max(0, l) : 0, r: r > l ? Math.max(0, W - r) : 0, at: t };
      return gut;
    }
    function onScreen(p) { var q = SP(p[0], p[1]); return q[0] > 10 && q[0] < W - 10 && q[1] > 60 && q[1] < H - 10; }
    function seen(list) { var v = list.filter(onScreen); return v.length ? v : list; }
    /* --- the page's own panels, so the fighting happens in the space you can actually see between them --- */
    var cov = { at: -1e9, r: [] };
    function covers(t) { // screen rectangles of the visible panels, bars and the footer (cached for 1.5 s)
      if (t - cov.at < 1500) return cov.r;
      var r = [];
      document.querySelectorAll('.pn, .top, footer, .foot').forEach(function (e) { var b = e.getBoundingClientRect(); if (b.width > 40 && b.height > 30 && b.bottom > 0 && b.top < H) r.push([b.left, b.top, b.right, b.bottom]); });
      cov = { at: t, r: r }; return r;
    }
    function freeAt(x, y, pad, t) {
      if (x < 8 || x > W - 8 || y < 64 || y > H - 8) return false;
      var r = covers(t); pad = pad || 0;
      for (var i = 0; i < r.length; i++) if (x > r[i][0] - pad && x < r[i][2] + pad && y > r[i][1] - pad && y < r[i][3] + pad) return false;
      return true;
    }
    function clearance(x, y, t) { // how far a screen point is from the nearest panel or window edge
      var r = covers(t), d = Math.min(x, W - x, y - 60, H - y);
      for (var i = 0; i < r.length; i++) { var dx = Math.max(r[i][0] - x, 0, x - r[i][2]), dy = Math.max(r[i][1] - y, 0, y - r[i][3]); d = Math.min(d, Math.hypot(dx, dy)); }
      return d;
    }
    function toPic(sx, sy) { return [(sx - camLeft - camX) / (camZ * BW), (sy - camY) / (camZ * BH)]; }
    function openSpot(t, side, minC) { // a visible point between the panels, on one side if asked (0 left, 1 right), with room round it
      if (!covers(t).length) return null;                                     // no panels (a bare page): the margin logic below decides
      var best = null, bc = -1;
      for (var k = 0; k < 40; k++) {
        var sx = side === undefined ? Math.random() * W : side ? W * (.5 + Math.random() * .5) : W * Math.random() * .5, sy = 70 + Math.random() * (H - 90);
        if (!freeAt(sx, sy, 0, t)) continue;
        var c = clearance(sx, sy, t); if (c > bc) { bc = c; best = [sx, sy]; }
      }
      return best && bc >= (minC || 18) ? toPic(best[0], best[1]) : null;
    }
    function aroundOpen(p, r, t) { // a point near p that you can see, if there is one
      for (var k = 0; k < 12; k++) { var q = around(p, r * (.5 + Math.random() * .7)), s = SP(q[0], q[1]); if (freeAt(s[0], s[1], 6, t)) return q; }
      return around(p, r);
    }
    function marginPoint(t) { // a point in the open margins; with no margins (a wide page), a band near the enemy's edge of the window
      var os = openSpot(t, Math.random() < (FOEX < .5 ? .75 : FOEX > .5 ? .25 : .5) ? 0 : 1, 26); if (os) return os;
      var g = gutters(t), sides = [], side, sx, sy = H * (.18 + Math.random() * .72);
      if (g.l > 70) sides.push(0);
      if (g.r > 70) sides.push(1);
      if (sides.length) { side = sides.length > 1 ? (Math.random() < (FOEX < .5 ? .75 : FOEX > .5 ? .25 : .5) ? 0 : 1) : sides[0]; sx = side ? W - g.r * (.2 + Math.random() * .6) : g.l * (.2 + Math.random() * .6); }
      else { side = Math.random() < (FOEX < .5 ? .75 : .25) ? 0 : 1; sx = side ? W * (.8 + Math.random() * .17) : W * (.03 + Math.random() * .17); }
      sx = Math.max(48, Math.min(W - 48, sx)); // the whole hull on screen
      return [(sx - camLeft - camX) / (camZ * BW), (sy - camY) / (camZ * BH)];
    }
    function sidePoint(side, t) { // a point in the margin on one side (0 left, 1 right): open space between the panels first
      var os = openSpot(t, side, 90) || openSpot(t, 1 - side, 90) || openSpot(t, side, 40) || openSpot(t, 1 - side, 40) || openSpot(t, undefined, 24); if (os) return os;
      var g = gutters(t), sx, sy = H * (.34 + Math.random() * .4), gw = side ? g.r : g.l;
      if (gw > 120) sx = side ? W - gw * (.3 + Math.random() * .4) : gw * (.3 + Math.random() * .4); else sx = side ? W * (.8 + Math.random() * .12) : W * (.08 + Math.random() * .12);
      return [(sx - camLeft - camX) / (camZ * BW), (sy - camY) / (camZ * BH)];
    }
    var SPACE = (BAT && BAT.space) || null; // where the picture is empty space (some ships fill the frame): hostiles appear only there
    function inSpace(p) { return !SPACE || SPACE.some(function (z) { return p[0] > z[0] && p[0] < z[2] && p[1] > z[1] && p[1] < z[3]; }); }
    function spacePoint(zs) { // a random point in an empty-space zone that is on screen
      zs = zs || SPACE;
      for (var k = 0; k < 20; k++) { var z = pick(zs), p = [z[0] + Math.random() * (z[2] - z[0]), z[1] + Math.random() * (z[3] - z[1])]; if (onScreen(p)) return p; }
      return null;
    }
    function openPoint(t) { // a margin point clear of the faction's own ships and of other hostiles
      var best = null;
      for (var k = 0; k < 14; k++) {
        var mp = (SPACE && k > 7) ? spacePoint() : marginPoint(t); if (!mp || !inSpace(mp)) continue;
        var ok = FRIENDS.every(function (q) { return Math.hypot(q[0] - mp[0], (q[1] - mp[1]) / ASP) > .08; }) &&
          hostiles.every(function (h) { return !h.alive || Math.hypot(h.p[0] - mp[0], (h.p[1] - mp[1]) / ASP) > .07; }) &&
          allies.every(function (u) { return !u.alive || Math.hypot(u.p[0] - mp[0], (u.p[1] - mp[1]) / ASP) > .06; });
        if (ok) return mp;
        best = best || mp;
      }
      return best;
    }
    /* --- firing: the same weapons for the faction's groups, its other ships, and the hostiles firing back --- */
    function shoot(c, from, to, h, own, t, al) {
      var j;
      function add(o) { o.c = c; o.foe = h; o.own = own; o.ally = al || null; shots.push(o); return o; }
      if (c.w === 'beam' || c.w === 'pulse') add({ w: c.w, p0: from, p1: to, t0: t, dur: c.w === 'pulse' ? 760 : between(c.dur[0], c.dur[1]), sw: Math.random() * 6.283, tick: 0 });
      /* long-lived links: energy neutraliser drain, sensor dampener, disintegrator ramp-up, mining laser, remote repair,
         stasis webifier, warp disruptor */
      else if (c.w === 'neut' || c.w === 'damp' || c.w === 'ramp' || c.w === 'mine' || c.w === 'rep' || c.w === 'web' || c.w === 'point') add({ w: c.w, p0: from, p1: to, t0: t, dur: between(c.dur[0], c.dur[1]), sw: Math.random() * 6.283, tick: 0 });
      else if (c.w === 'lance') add({ w: 'lance', p0: from, p1: to, t0: t, dur: c.dur || 2600, fired: false });
      else if (c.w === 'arc') { // vorton chain lightning: hits one target and jumps on to the next ones
        var chain = [from, to], hs = [h];
        if (own || !h) { var left = (c.to || []).slice(); for (j = 0; j < (c.jumps || 2) && left.length; j++) { var nx = left.splice(Math.floor(Math.random() * left.length), 1)[0]; chain.push(jit(nx, .03)); hs.push(null); } }
        else { var prv = h; for (j = 0; j < (c.jumps || 2); j++) { var nh = nearest(prv.p, hs, t); if (!nh) break; chain.push(jit(nh.p, .006)); hs.push(nh); lock(nh, t); prv = nh; } }
        add({ w: 'arc', pts: chain, p0: from, p1: to, t0: t, dur: 420, seed: 0, at: -1 }).foes = hs;
      }
      else if (c.w === 'rail') add({ w: 'rail', p0: from, p1: to, t0: t, dur: 240 });
      else if (c.w === 'bolt') { for (var b = 0; b < (c.burst || 3); b++) add({ w: 'bolt', p0: from, p1: jit(to, .008), t0: t + b * 85, dur: 260 }); }
      else if (c.w === 'auto') { for (var a = 0; a < 7; a++) { var o = add({ w: 'auto', p0: from, p1: jit(to, .02), t0: t + a * 55, dur: 300 }); if (a % 2) { o.foe = null; o.own = false; } } }
      else if (c.w === 'shell') { add({ w: 'shell', p0: from, p1: to, t0: t, dur: 340 }); part({ k: 'flash', x: from[0], y: from[1], age: 0, life: 200, s: .02, col: '255,220,150' }); part({ k: 'smoke', x: from[0], y: from[1], vx: 0, vy: -.000004, age: 0, life: 1400, s: .02, col: '140,130,120' }); }
      else if (c.w === 'missile') {
        var md = c.mdur || [1400, 2200], bd = c.bend === undefined ? .5 : c.bend;
        if (c.salvo) c.from.forEach(function (lp, m) { // every launcher on the hull fires at once
          add({ w: 'missile', p0: jit(lp, .003), p1: jit(to, .012), t0: t + m * 45, dur: between(md[0], md[1]), bend: (Math.random() - .5) * bd, puff: 0 });
          part({ k: 'flash', x: lp[0], y: lp[1], age: 0, life: 260, s: .01, col: '255,220,170' });
        });
        else for (var m = 0; m < (c.volley || 3); m++) add({ w: 'missile', p0: jit(from, .01), p1: jit(to, .015), t0: t + m * 130, dur: between(md[0], md[1]), bend: (Math.random() - .5) * bd, puff: 0 });
      }
      else if (c.w === 'bomb') add({ w: 'bomb', p0: from, p1: jit(to, .01), t0: t, dur: between(1800, 2400) });
      else if (c.w === 'ecm') add({ w: 'ecm', p0: from, p1: to, t0: t, dur: 1500, at: -1 });
      else if (c.w === 'survey') part({ k: 'survey', x: from[0], y: from[1], age: 0, life: 2400, s: c.r || .12 });
      else if (c.w === 'shipscan') { add({ w: 'shipscan', p0: from, p1: to, foe: h, t0: t, dur: 1800, sw: 0, tick: 0 }); if (h && h.t) note('Ship scan: ' + h.t.name, '170,210,255'); }
    }
    var OWNPTS = (BAT && BAT.own) || null;
    function ownPick(t, list, from) { // what a hostile shoots at: one of the nearer of the faction's ships, outside the picture or in it
      var av = allies.filter(function (u) { return u.alive && !u.cloakAt && t - u.born > 900 && onScreen(u.p); });
      if (from && av.length > 2) av = av.sort(function (a, b) { return dist(a.p, from) - dist(b.p, from); }).slice(0, 3);
      if (av.length && Math.random() < .55) { var u = pick(av); return { p: jit(u.p, .004), u: u }; }
      var L = list || OWNPTS || FRIENDS; if (!L || !L.length) L = [[.5, .5]];
      L = seen(L); if (from && L.length > 3) L = L.slice().sort(function (a, b) { return dist(a, from) - dist(b, from); }).slice(0, 3);
      return { p: jit(pick(L), .015), u: null };
    }
    var RANGE = { pulse: .6, bolt: .42, auto: .5, web: .35, neut: .45, point: .6, arc: .55, ramp: .55, ecm: .7, damp: .7 };
    function dist(a, b) { return Math.hypot(a[0] - b[0], (a[1] - b[1]) / ASP); }
    function aim(from, c, t) { // the fleet's primary if it is in reach of this weapon, else the nearest hostile it can reach
      var h = target(t, c.prefer), R = c.range || RANGE[c.w];
      if (!R || !h || dist(h.p, from) <= R) return h;
      var best = null, bd = 1e9; hostiles.forEach(function (x) { if (!live(x, t)) return; var d = dist(x.p, from); if (d < bd) { bd = d; best = x; } });
      return best;
    }
    function fire(gr, t) {
      var c = gr.c, from, to, h = null, own = !!c.hit, al = null;
      if (own) { var src = target(t); from = src ? jit(src.p, .004) : pick(seen(c.from)); var o = ownPick(t, c.to, from); to = o.p; al = o.u; } // incoming: a hostile fires on the faction
      else if (c.fixed) { from = pick(seen(c.from)); to = jit(pick(seen(c.to)), .006); }                                                 // aimed at real things in the picture (rock, friends)
      else {
        from = pick(seen(c.from)); h = aim(from, c, t); var pool = c.to || BAT.foe.map(fp); if (!h && (c.needs || !pool.length)) return; // nothing to shoot at
        to = h ? jit(h.p, .006) : jit(pick(seen(pool)), .02); lock(h, t);
      }
      shoot(c, from, to, h, own, t, al);
    }
    function lerp(a, b, f) { return [a[0] + (b[0] - a[0]) * f, a[1] + (b[1] - a[1]) * f]; }
    function curve(s, f) { // missiles fly a gentle arc
      var mx = (s.p0[0] + s.p1[0]) / 2, my = (s.p0[1] + s.p1[1]) / 2, dx = s.p1[0] - s.p0[0], dy = (s.p1[1] - s.p0[1]) / ASP;
      var cx = mx - dy * s.bend, cy = my + dx * s.bend * ASP, u = 1 - f;
      return [u * u * s.p0[0] + 2 * u * f * cx + f * f * s.p1[0], u * u * s.p0[1] + 2 * u * f * cy + f * f * s.p1[1]];
    }

    /* --- ship silhouettes: a dark hull against the art, its upper edges catching the light, engines lit ---
       Each race's hull reads as that race at a glance: Amarr long and domed with a tall arch, Caldari angular with
       fins, Gallente rounded, Minmatar spindly and lopsided, Drifter a long black blade, Triglavian a trident, Jove a
       manta, Sleeper round, CONCORD swept wings, ORE a boxy hauler. Nose at +x, 1 unit long. */
    var HULLS = {
      generic: [[.55, 0], [.22, -.07], [.06, -.12], [-.18, -.13], [-.3, -.24], [-.44, -.25], [-.4, -.1], [-.5, -.08], [-.5, .08], [-.4, .1], [-.44, .25], [-.3, .24], [-.18, .13], [.06, .12], [.22, .07]],
      amarr: [[.55, 0], [.38, -.06], [.2, -.1], [.08, -.24], [-.06, -.3], [-.16, -.26], [-.2, -.12], [-.42, -.12], [-.5, -.06], [-.5, .07], [-.42, .12], [-.18, .14], [.1, .12], [.36, .06]],
      caldari: [[.5, 0], [.36, -.05], [.12, -.06], [.04, -.28], [-.12, -.28], [-.18, -.08], [-.46, -.1], [-.5, -.04], [-.5, .04], [-.46, .1], [-.18, .08], [-.12, .24], [.02, .24], [.1, .06], [.36, .05]],
      gallente: [[.5, 0], [.44, -.09], [.28, -.15], [.04, -.17], [-.2, -.2], [-.42, -.15], [-.5, -.05], [-.5, .05], [-.42, .15], [-.2, .2], [.04, .17], [.28, .15], [.44, .09]],
      minmatar: [[.55, -.02], [.22, -.05], [.06, -.24], [-.04, -.24], [-.02, -.07], [-.3, -.07], [-.5, -.16], [-.5, .03], [-.3, .06], [-.1, .08], [-.16, .27], [-.05, .27], [.1, .06], [.55, .02]],
      drifter: [[.62, 0], [.2, -.06], [-.1, -.1], [-.32, -.16], [-.5, -.06], [-.46, 0], [-.5, .06], [-.32, .16], [-.1, .1], [.2, .06]],
      trig: [[.55, 0], [.18, -.05], [.26, -.22], [.02, -.12], [-.3, -.18], [-.5, -.06], [-.5, .06], [-.3, .18], [.02, .12], [.26, .22], [.18, .05]],
      edencom: [[.5, 0], [.3, -.12], [0, -.14], [-.2, -.24], [-.5, -.16], [-.42, 0], [-.5, .16], [-.2, .24], [0, .14], [.3, .12]],
      jove: [[.55, 0], [.3, -.05], [.05, -.1], [-.2, -.34], [-.38, -.3], [-.3, -.1], [-.5, -.04], [-.5, .04], [-.3, .1], [-.38, .3], [-.2, .34], [.05, .1], [.3, .05]],
      sleeper: [[.42, 0], [.26, -.24], [-.1, -.34], [-.4, -.2], [-.5, 0], [-.4, .2], [-.1, .34], [.26, .24]],
      concord: [[.5, 0], [.15, -.08], [-.1, -.42], [-.22, -.42], [-.2, -.1], [-.5, -.06], [-.5, .06], [-.2, .1], [-.22, .42], [-.1, .42], [.15, .08]],
      ore: [[.46, -.06], [.32, -.16], [-.3, -.18], [-.5, -.1], [-.5, .1], [-.3, .18], [.32, .16], [.46, .06]],
      sansha: [[.55, 0], [.3, -.05], [.12, -.2], [-.04, -.14], [-.2, -.26], [-.5, -.08], [-.5, .08], [-.2, .26], [-.04, .14], [.12, .2], [.3, .05]],
      probe: [[.5, 0], [0, -.35], [-.5, 0], [0, .35]]
    };
    var RACE = { amarr: ['255,214,140', '255,200,120'], caldari: ['190,210,235', '140,200,255'], gallente: ['175,225,195', '110,255,200'], minmatar: ['235,180,140', '255,160,90'],
                 drifter: ['150,240,255', '170,255,250'], trig: ['255,150,120', '255,90,60'], edencom: ['200,225,255', '150,210,255'], jove: ['170,255,190', '150,255,170'],
                 sleeper: ['210,215,200', '255,240,200'], concord: ['190,215,255', '150,200,255'], ore: ['240,200,130', '255,210,140'], sansha: ['170,230,170', '150,255,140'],
                 guristas: ['230,215,160', '255,214,120'], serpentis: ['190,230,160', '190,255,120'], blood: ['230,150,140', '255,90,70'], generic: ['200,212,230', null] };
    var HULLOF = { guristas: 'caldari', serpentis: 'gallente', blood: 'amarr' };
    var CLS = { fighter: 7, drone: 5, probe: 4, frigate: 16, destroyer: 20, cruiser: 26, bc: 33, bs: 42, cap: 60, super: 76 };
    function turn(a, b, k) { var d = Math.atan2(Math.sin(b - a), Math.cos(b - a)); return a + Math.max(-k, Math.min(k, d)); }
    function drawShip(p, L, hd, race, fade, eng, t, boost, nm, far) {
      var RR = nm ? rend(nm, lite ? 128 : 256) : null;
      if (RR && RR.c) { // the ship itself (its render), with its engines lit at the stern
        var c0 = Math.cos(hd), s0 = Math.sin(hd), bo0 = boost || 1, fl0 = .8 + .2 * Math.sin(t / 47 + p[0]), en0 = eng || (RACE[race] || RACE.generic)[1] || FENG;
        var ps0; if (!lite) ps0 = drawLit(RR, p, L, hd, fade, far); else { gb.save(); gb.translate(p[0], p[1]); ps0 = drawRend(RR.c, L, hd, .97 * fade, undefined, RR); gb.restore(); }
        c0 = Math.cos(ps0.hd); s0 = Math.sin(ps0.hd);
        var ex = p[0] - c0 * shipPx(L) * .36, ey = p[1] - s0 * shipPx(L) * .36;
        blob(ex, ey, Math.max(2, L * .17) * fl0 * bo0, en0, .5 * fade); blob(ex, ey, Math.max(1, L * .05), '255,255,255', .65 * fade);
        if (bo0 > 1) line([ex, ey], [ex - c0 * L * .8 * (bo0 - .5), ey - s0 * L * .8 * (bo0 - .5)], Math.max(1, L * .09), en0, .2 * fade * bo0);
        return;
      }
      var pts0 = HULLS[HULLOF[race] || race] || HULLS.generic, rc = RACE[race] || RACE.generic, c = Math.cos(hd), s = Math.sin(hd), i, fl = .8 + .2 * Math.sin(t / 47 + p[0]);
      var fy = c < 0 ? -1 : 1; // keep the hull the right way up whichever way it faces, so the lit edge stays on top
      function q(v) { return [p[0] + c * v[0] * L - s * v[1] * fy * L, p[1] + s * v[0] * L + c * v[1] * fy * L]; }
      var pts = pts0.map(q), half = Math.ceil(pts.length / 2);
      eng = eng || rc[1] || FENG;
      gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = .85 * fade; gb.fillStyle = 'rgb(14,16,22)';
      gb.beginPath(); for (i = 0; i < pts.length; i++) { if (i) gb.lineTo(pts[i][0], pts[i][1]); else gb.moveTo(pts[i][0], pts[i][1]); } gb.closePath(); gb.fill();
      gb.globalCompositeOperation = 'lighter';
      gb.globalAlpha = .55 * fade; gb.strokeStyle = 'rgb(' + rc[0] + ')'; gb.lineWidth = Math.max(.8, LW * .9);
      gb.beginPath(); for (i = 0; i < half; i++) { if (i) gb.lineTo(pts[i][0], pts[i][1]); else gb.moveTo(pts[i][0], pts[i][1]); } gb.stroke();          // lit upper edge
      gb.globalAlpha = .22 * fade; gb.beginPath(); gb.moveTo(pts[0][0], pts[0][1]); for (i = pts.length - 1; i >= half; i--) gb.lineTo(pts[i][0], pts[i][1]); gb.stroke();
      if (race === 'probe') { blob(p[0], p[1], L * 1.4, eng, .7 * fade); return; }
      var bo = boost || 1, e1 = q([-.5, -.05]), e2 = q([-.5, .05]);
      [e1, e2].forEach(function (e) { blob(e[0], e[1], Math.max(2, L * .2) * fl * bo, eng, .85 * fade); blob(e[0], e[1], Math.max(1, L * .06), '255,255,255', .9 * fade); });
      line(q([-.5, 0]), q([-1.1 - .8 * (bo - 1), 0]), Math.max(1, L * .09), eng, .18 * fade * bo);                                                       // faint exhaust
    }
    function ship(p, L, hd, t, fade, eng) { drawShip(p, L, hd, 'generic', fade, eng, t); }
    /* EVE-style label beside a bracket: the ship in capitals, its owner under it. Blue for the faction's own, red for hostiles. */
    var OWNLBL = '140,200,255', FOELBL = '255,125,115';
    var lbls = []; // labels drawn this frame, so two never sit on top of each other
    function label(p, B, name, who, col, a) {
      if (!name || a <= .02) return;
      var x = p[0] + B + 5, y = p[1] - B * .8, right = x + 150 > W, nm = name.toUpperCase();
      gb.font = '600 10px ' + FONT; var wd = Math.max(gb.measureText(nm).width, who ? (gb.font = '400 10px ' + FONT, gb.measureText(who).width) : 0) + 8, ht = who ? 26 : 14;
      if (right) x = p[0] - B - 5;
      var bx = right ? x - wd + 4 : x - 4, by = y - 2;
      for (var i = 0; i < lbls.length; i++) { var o = lbls[i]; if (bx < o[0] + o[2] && bx + wd > o[0] && by < o[1] + o[3] && by + ht > o[1]) return; }
      lbls.push([bx, by, wd, ht]);
      gb.globalCompositeOperation = 'source-over'; gb.textBaseline = 'top'; gb.textAlign = right ? 'right' : 'left';
      gb.globalAlpha = a * .5; gb.fillStyle = 'rgb(4,6,10)'; gb.fillRect(bx, by, wd, ht);                       // a dark backing so it reads on bright art
      gb.globalAlpha = a; gb.fillStyle = 'rgb(' + col + ')'; gb.font = '600 10px ' + FONT; gb.fillText(nm, x, y);
      if (who) { gb.globalAlpha = a * .75; gb.font = '400 10px ' + FONT; gb.fillText(who, x, y + 12); }
      gb.textAlign = 'left'; gb.globalCompositeOperation = 'lighter';
    }
    /* EVE's target bracket: four corners that close in and blink while it locks, then hold steady */
    function bracket(p, B, k) {
      var s = B * (1 + 1.2 * Math.max(0, 1 - k / 600)), cl = s * .4, a = k < 600 ? (Math.floor(k / 90) % 2 ? .25 : .55) : .4;
      gb.globalAlpha = a; gb.strokeStyle = 'rgb(255,85,70)'; gb.lineWidth = LW; gb.beginPath();
      [[-1, -1], [1, -1], [1, 1], [-1, 1]].forEach(function (q) { var x = p[0] + q[0] * s, y = p[1] + q[1] * s * .75; gb.moveTo(x - q[0] * cl, y); gb.lineTo(x, y); gb.lineTo(x, y - q[1] * cl); });
      gb.stroke();
    }
    function drawHostiles(t, dt) {
      for (var i = 0; i < hostiles.length; i++) {
        var h = hostiles[i]; if (!h.alive) continue;
        var age = t - h.born; if (age < 0) continue;
        if (t - h.hitAt > 5000 && h.sh < 1) h.sh = Math.min(1, h.sh + dt * .00004); // shields come back if left alone
        var p = SP(h.p[0], h.p[1]), z = h.size, ty = h.t, L = ty ? LW * CLS[ty.cls || 'cruiser'] * (ty.scale || SCALE) : LW * 24 * z, wf = 1, bo = 1;
        if (age < 1000) { // warping in: a streak of light that shortens to a point, then a flash
          var f = age / 1000, Lw = (1 - f) * (1 - f) * .3 * PX(), tl = [p[0] - Math.cos(h.hd) * Lw, p[1] - Math.sin(h.hd) * Lw];
          line(tl, p, LW * 2.6, '190,215,255', .35 * (1 - f * .5)); line(tl, p, LW, '255,255,255', .8 * (1 - f * .5));
          if (f > .55) blob(p[0], p[1], LW * 30 * (1 - f), '210,230,255', (1 - f) * 2);
        }
        /* trying to get away: it turns, its engines flare while it aligns, then it warps. A warp disruptor or
           scrambler on it (a 'point' link, or a bubble) makes the warp drive spool up and collapse instead. */
        if (h.warp) {
          var wa = t - h.warp.t0;
          if (h.warp.st === 'align') {
            h.hd = turn(h.hd, h.warp.dir, dt * .0015); bo = 1.8 + .4 * Math.sin(t / 60);
            if (wa > 1600) { h.warp.st = (t - h.pointAt < 800) ? 'fail' : 'out'; h.warp.t0 = t; wa = 0; if (h.warp.st === 'fail') { part({ k: 'ring', x: h.p[0], y: h.p[1], age: 0, life: 600, s: .03, col: '255,90,80' }); note((ty ? ty.name : 'Hostile') + ': warp drive disrupted', '255,175,95'); } else note((ty ? ty.name : 'Hostile') + ' warped off', '200,215,235'); }
          }
          if (h.warp.st === 'fail') { var ff = wa / 700, sl = L * 4 * Math.sin(Math.min(1, ff) * Math.PI); line(p, [p[0] + Math.cos(h.hd) * sl, p[1] + Math.sin(h.hd) * sl], LW * 1.6, '200,220,255', .6 * (1 - ff)); if (ff >= 1) h.warp = null; }
          else if (h.warp.st === 'out') {
            var fo = wa / 650, so = .35 * PX() * fo * fo; wf = 1 - fo;
            line(p, [p[0] + Math.cos(h.hd) * so, p[1] + Math.sin(h.hd) * so], LW * 2.4, '190,215,255', .5 * (1 - fo)); line(p, [p[0] + Math.cos(h.hd) * so, p[1] + Math.sin(h.hd) * so], LW, '255,255,255', .8 * (1 - fo));
            if (fo >= 1) { h.alive = false; if (h === primary) primary = null; if (!h.victim) later.push({ t: t + 4000 + Math.random() * 4000, f: (function (hh) { return function (tt) { respawn(hh, tt); }; })(h) }); continue; }
          }
        } else if (ty && ty.runner && h.ar < .65 && !h.tried && age > 1500 && !h.dying) { h.tried = true; note(ty.name + ' is aligning out', '255,215,150'); h.warp = { st: 'align', t0: t, dir: (h.p[0] < .5 ? Math.PI : 0) + (Math.random() - .5) * .8 }; }
        if ((h.margin || (ty && !h.art)) && age > 450) {
          var fade = Math.min(1, (age - 450) / 400) * wf, hd2 = h.hd + Math.sin(t / 2300 + h.bob) * .05;
          if (ty) drawShip(p, L, hd2, ty.race, fade, ty.eng || FENG, t, bo, ty.name, h.margin ? .05 : 0); else ship(p, L, hd2, t, fade, FENG);
        }
        if (h.ar < .55) { // burning
          if (Math.random() < .3) blob(p[0] + (Math.random() - .5) * LW * 6, p[1] + (Math.random() - .5) * LW * 4, LW * (2 + Math.random() * 3), '255,140,60', .6);
          if (t - h.smk > 260) { h.smk = t; part({ k: 'smoke', x: h.p[0], y: h.p[1], vx: (Math.random() - .5) * .000005, vy: -.000005, age: 0, life: 1500, s: .007 * z, col: '110,100,95' }); }
        }
        if (t - h.lockAt < 7000 && age > 700) {
          var B = ty ? Math.max(LW * 12, shipPx(L) * .5) : LW * (h.margin ? 17 * z : 24);
          bracket(p, B, t - h.lock0);
          if (ty && W > 700) label(p, B, ty.name, ty.who, FOELBL, .75 * wf);
        }
        if (!ty || !live(h, t) || h.warp) continue;
        /* it fires back, with its own weapon, at the faction's ships */
        if (ty.w && t > h.next && onScreen(h.p)) { h.next = t + between(ty.gap[0], ty.gap[1]) * (lite ? 1.6 : 1); var o = ownPick(t, ty.to, h.p); shoot(ty, jit(h.p, .004), o.p, null, true, t, o.u); }
        /* its logistics repair whichever friend is worst off */
        if (ty.logi && t > h.lnext) {
          h.lnext = t + between(3500, 6000);
          var hurt = null, worst = 1.85;
          hostiles.forEach(function (o2) { if (o2 === h || !live(o2, t)) return; var v = o2.sh + o2.ar; if (v < worst && Math.hypot(o2.p[0] - h.p[0], (o2.p[1] - h.p[1]) / ASP) < .5) { worst = v; hurt = o2; } });
          if (hurt) shots.push({ w: 'rep', p0: h.p, p1: hurt.p, t0: t, dur: 3200, c: { col: ty.col, core: '255,255,255', plus: ty.plus || ty.col, kind: ty.logi, width: 1.1 }, heal: hurt, sw: 0, tick: 0, own: false, foe: null });
        }
      }
    }

    /* --- the faction's ships outside the picture: placed (BAT.allies), or arriving by cyno, bridge or warp --- */
    function mkAlly(t, p, ty, how) {
      var u = { p: p.slice(), t: ty, alive: true, born: t, how: how || null, hd: ty.hd !== undefined ? ty.hd : (p[0] < .5 ? 0 : Math.PI), bob: Math.random() * 6.283,
                next: (t < -1e8 ? 0 : t) + 1200 + Math.random() * 1500, os: ty.os ? 1 : 0, osAt: -1e9, dd: false, cloakAt: 0, dest: null, tgt: null };
      allies.push(u); return u;
    }
    if (BAT && BAT.allies) BAT.allies.forEach(function (ty) { mkAlly(-1e9, ty.pos, ty, null); }); // placed ones: ty.pos is where it sits, ty.at what it works on
    function allyHit(u, s, t) {
      var z = CLS[u.t.cls || 'cruiser'] / 30;
      if (u.os > 0) { // Drifter overshield: a blue shell takes the hit; when it breaks, the superweapon answers
        u.os -= (s.c.dmg || DMG[s.w] || .02) * 1.5;
        part({ k: 'shell', x: u.p[0], y: u.p[1], age: 0, life: 380, s: .03 * z, col: '120,190,255' });
        if (u.os <= 0) {
          u.osAt = t; note(u.t.name + ': overshield down', '150,210,255'); part({ k: 'ring', x: u.p[0], y: u.p[1], age: 0, life: 800, s: .07 * z, col: '120,190,255' }); sparks(u.p, lite ? 6 : 14, '150,210,255', .0003);
          if (u.t.dd && !u.dd) { u.dd = true; later.push({ t: t + 300, f: function (tt) { superweapon(u, tt); } }); }
        }
        return;
      }
      impact(s.p1, s.w, (u.t.tank || TANK) === 'shield' ? 'shield' : 'armor', s.p0, s.c, u.t.shield || OWNSH, z);
    }
    function superweapon(u, t) { // a doomsday-class weapon: charge, then one beam that kills what it touches
      var h = target(t, 'bs') || target(t); if (!h || !u.alive) return; lock(h, t); note(u.t.name + ': superweapon charging' + (h.t ? ' on ' + h.t.name : ''), '190,255,240');
      shots.push({ w: 'lance', p0: u.p.slice(), p1: jit(h.p, .004), t0: t, dur: 2600, fired: false, foe: h, own: false, src: u, c: { col: u.t.ddCol || '190,255,240', core: '255,255,255', width: 3.6, charge: .45, dmg: 99 } });
    }
    function drawAllies(t, dt) {
      for (var i = allies.length - 1; i >= 0; i--) {
        var u = allies[i];
        if (!u.alive) { allies.splice(i, 1); continue; }
        var age = t - u.born, ty = u.t, p, L = LW * CLS[ty.cls || 'cruiser'] * (ty.scale || SCALE), fade = 1, f;
        if (u.drop && !u.jumpAt && !u.cloakAt && age > 900) { // no two hulls on top of each other
          var Lu = shipPx(L) / PX();
          for (var j9 = 0; j9 < allies.length; j9++) { var w9 = allies[j9]; if (w9 === u || !w9.alive || !w9.drop) continue;
            var ex9 = u.p[0] - w9.p[0], ey9 = (u.p[1] - w9.p[1]) / ASP, ed9 = Math.hypot(ex9, ey9), need9 = (Lu + shipPx(LW * CLS[w9.t.cls || 'cruiser'] * (w9.t.scale || SCALE)) / PX()) * .55;
            if (ed9 < 1e-6) { u.p[0] += .0005; continue; }
            if (ed9 < need9) { var pu9 = Math.min(need9 - ed9, dt * .000025); u.p[0] += ex9 / ed9 * pu9; u.p[1] += ey9 / ed9 * pu9 * ASP; } }
        }
        if (u.dest) { // flying to where it fights from
          var dx = u.dest[0] - u.p[0], dy = (u.dest[1] - u.p[1]) / ASP, dd = Math.hypot(dx, dy), st = Math.min(dd, (ty.speed || .00012) * dt);
          if (dd > 1e-5) { u.p[0] += dx / dd * st; u.p[1] += dy / dd * st * ASP; u.hd = turn(u.hd, Math.atan2(dy, dx), dt * .004); u.mv = t; } else u.dest = null;
        } else if (u.tgt && u.tgt.alive) u.hd = turn(u.hd, Math.atan2((u.tgt.p[1] - u.p[1]) / ASP, u.tgt.p[0] - u.p[0]), dt * .0015);
        p = SP(u.p[0], u.p[1]);
        if ((u.how === 'cyno' || u.how === 'bridge') && !u.fx) { // a jump drive arrival at the cyno, or a ship bridged in to it
          u.fx = 1; jumpFx(u.p, L / PX(), false, ty.cap); note(ty.name + (u.how === 'cyno' ? ' jumped in' : ' bridged in'), '150,200,255');
        }
        if (u.how === 'warp' && age < 1000) {
          f = age / 1000; var Lw = (1 - f) * (1 - f) * .3 * PX(), tl = [p[0] - Math.cos(u.hd) * Lw, p[1] - Math.sin(u.hd) * Lw];
          line(tl, p, LW * 2.6, '190,215,255', .35 * (1 - f * .5)); line(tl, p, LW, '255,255,255', .8 * (1 - f * .5));
        }
        if (u.jumpAt && t > u.jumpAt) { // jumping out (jump drive, or through a portal): the iris, the sphere, then the streak takes the hull
          if (!u.jo) { u.jo = 1; jumpFx(u.p, L / PX(), true, ty.cap); note(ty.name + (u.via ? ' jumped out through the portal' : ' jumped out'), '150,200,255'); }
          f = (t - u.jumpAt) / 1400; if (f >= 1) { u.alive = false; continue; }
          fade = f < .72 ? 1 : Math.max(0, 1 - (f - .72) / .08);
        }
        if (u.cloakAt && t > u.cloakAt) { // cloaking: a wave of hexagon light sweeps along the hull, the ship is gone behind it
          f = (t - u.cloakAt) / 1000; if (f >= 1) { u.alive = false; continue; }
          fade = Math.max(0, 1 - f * 1.15); if (!u.cl) { u.cl = 1; part({ k: 'cloak', x: u.p[0], y: u.p[1], age: 0, life: 1100, s: L / PX(), hd: u.hd }); }
        }
        fade *= u.how ? Math.max(0, Math.min(1, (age - (u.how === 'warp' || u.how === 'decloak' ? 250 : 650)) / 450)) : 1;
        if (u.mv && t - u.mv < 120) { // under way: MWD lit as it sets off, an engine plume, a fading trail
          var ec2 = ty.eng || '150,195,255', bx = p[0] - Math.cos(u.hd) * L * .55, by = p[1] - Math.sin(u.hd) * L * .55;
          if (!u.mwdAt || t - u.mwdAt > 9000) { u.mwdAt = t; part({ k: 'mwd', x: u.p[0] - Math.cos(u.hd) * L / PX() * .5, y: u.p[1] - Math.sin(u.hd) * L / PX() * .5 * ASP, age: 0, life: 700, s: L / PX() * 1.6, col: ec2 }); }
          u.tr = u.tr || []; if (!u.trAt || t - u.trAt > 45) { u.trAt = t; u.tr.push([u.p[0], u.p[1]]); if (u.tr.length > 14) u.tr.shift(); }
          for (var q18 = 1; q18 < u.tr.length; q18++) { var ta = SP(u.tr[q18 - 1][0], u.tr[q18 - 1][1]), tb = SP(u.tr[q18][0], u.tr[q18][1]); line(ta, tb, LW * 2.2 * q18 / u.tr.length, ec2, .35 * fade * q18 / u.tr.length); }
          gb.save(); gb.translate(bx, by); gb.rotate(u.hd + Math.PI); gb.globalAlpha = .55 * fade; gb.drawImage(spr(ec2), -L * .15, -L * .22, L * 1.3, L * .44); gb.globalAlpha = .8 * fade; gb.drawImage(spr('235,245,255'), -L * .08, -L * .08, L * .4, L * .16); gb.restore();
        } else if (u.tr) u.tr = null;
        drawShip(p, L, u.hd + Math.sin(t / 2500 + u.bob) * .04, ty.race, fade, ty.eng, t, 1, ty.name, ty.far || 0);
        if (u.os > 0 && age > 900) { gb.globalAlpha = .1 + .05 * Math.sin(t / 400 + u.bob); gb.strokeStyle = 'rgb(120,190,255)'; gb.lineWidth = LW; gb.beginPath(); gb.ellipse(p[0], p[1], L * .85, L * .5, 0, 0, 6.283); gb.stroke(); }
        var la = u.drop ? Math.max(0, Math.min(1, (6500 - age) / 1500)) : 1;
        if (W > 700 && fade > .3 && la > 0) label(p, shipPx(L) * .5, ty.name, ty.who, OWNLBL, .6 * fade * la);
        if (ty.w && !u.cloakAt && !u.jumpAt && age > 1300 && t > u.next) {
          u.next = t + between(ty.gap[0], ty.gap[1]) * (lite ? 1.6 : 1);
          var h = ty.at ? null : aim(u.p, ty, t);
          if (ty.at || h) { u.tgt = h; lock(h, t); // ty.n: modules fired together (a Hulk's three strip miners), from along the hull to points round the rock
            for (var b9 = 0, nb9 = ty.n || 1; b9 < nb9; b9++) { var of9 = (b9 - (nb9 - 1) / 2) * .007;
              shoot(ty, jit([u.p[0] + Math.cos(u.hd) * of9, u.p[1] + Math.sin(u.hd) * of9 * ASP], .002), ty.at ? jit(ty.at, nb9 > 1 ? .014 : .01) : jit(h.p, .006), h, false, t, null); } }
        }
        if (ty.os && u.os <= 0 && t - u.osAt > 12000) { u.os = 1; u.dd = false; part({ k: 'shell', x: u.p[0], y: u.p[1], age: 0, life: 900, s: .035 * L / (LW * 34), col: '120,190,255' }); }
      }
    }
    function drawTags(t) { // names on ships that are part of the picture
      if (!BAT.tags || W <= 700) return;
      BAT.tags.forEach(function (g) { if (!onScreen(g.p)) return; label(SP(g.p[0], g.p[1]), LW * (g.r || 16), g.name, g.who, OWNLBL, .5); });
    }

    /* --- hotdrop (BAT.drop): a target lands; a covert ops frigate in the picture decloaks on it, points it and lights a
       covert cynosural field; black ops battleships jump in to the cyno, one opens a covert jump portal and bridges in
       stealth bombers and recons; they kill it, cloak up and are gone. Then the next one. --- */
    var DROP = BAT && BAT.drop, drop = { st: 'wait', next: (DROP && DROP.first) || 2500 }, beacons = [];
    function shuffle(a) { a = a.slice(); for (var i = a.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)), x = a[i]; a[i] = a[j]; a[j] = x; } return a; }
    function around(p, r) { var a = Math.random() * 6.283; return [p[0] + Math.cos(a) * r, p[1] + Math.sin(a) * r * ASP * .6]; }
    function roomyNear(p, r0, r1, t, avoid) { // a visible point r0..r1 from p, as far as it can be from the ships already there
      var best = null, bs = -1;
      for (var k = 0; k < 18; k++) {
        var an = Math.random() * 6.283, r = r0 + Math.random() * (r1 - r0), q = [p[0] + Math.cos(an) * r, p[1] + Math.sin(an) * r * ASP], s = SP(q[0], q[1]);
        if (!freeAt(s[0], s[1], 6, t)) continue;
        var md = 9;
        allies.forEach(function (w) { if (w.alive) { md = Math.min(md, Math.hypot(w.p[0] - q[0], (w.p[1] - q[1]) / ASP)); if (w.dest) md = Math.min(md, Math.hypot(w.dest[0] - q[0], (w.dest[1] - q[1]) / ASP)); } });
        (avoid || []).forEach(function (w) { md = Math.min(md, Math.hypot(w[0] - q[0], (w[1] - q[1]) / ASP)); });
        if (md > bs) { bs = md; best = q; }
      }
      return best || aroundOpen(p, r1, t);
    }
    function dropTick(t) {
      if (!DROP || !camZ) return;
      var sc = drop.sc || DROP.scout, sn = DROP.scoutName || 'Pacifier';
      if (drop.st === 'wait' && t > drop.next) {
        drop.k = (drop.k || 0) + 1;
        var aside = DROP.alt && drop.k % 2 === 0 ? DROP.alt.side : null, ss = SP(DROP.scout[0], DROP.scout[1]);
        if (aside === null && DROP.alt && (covers(t).length || !freeAt(ss[0], ss[1], 12, t))) aside = 1 - DROP.alt.side; // on a page with panels (or the picture's scout behind one) a spawned scout runs it, where there is most room
        drop.alt = aside !== null; drop.side = aside;
        var mp = drop.alt ? sidePoint(aside, t) : ((DROP.land && spacePoint(DROP.land)) || openPoint(t)); if (!mp) { drop.next = t + 2000; return; }
        drop.sc = drop.alt ? aroundOpen([mp[0], mp[1] - .085], .02, t) : DROP.scout;
        var v = hostile(mp, true, t, pick(DROP.victims)); v.victim = true; hostiles.push(v);
        drop.v = v; drop.st = 'land'; drop.at = t + (DROP.landWait || 3200);
        later.push({ t: t + 900, f: function () { var dg = (v.t.who || '').replace(/^Target,?\s*/i, ''); note(v.t.name + ' landed on grid' + (dg ? ' (' + dg + ')' : ''), '255,200,150'); } });
      } else if (drop.st === 'land' && t > drop.at) {
        part({ k: 'cloak', x: sc[0], y: sc[1], age: 0, life: 1000, s: .05, rev: true });                       // decloak
        if (drop.alt) { var su = mkAlly(t, sc, DROP.alt.ship, 'decloak'); su.drop = 1; su.hd = Math.atan2((drop.v.p[1] - sc[1]) / ASP, drop.v.p[0] - sc[0]); }
        note(sn + ' decloaked', '150,200,255');
        shots.push({ w: 'point', p0: sc, p1: drop.v.p, c: { col: DROP.pointCol || '255,120,90', scram: true }, foe: drop.v, t0: t + 400, dur: 40000, sw: 0, tick: 0 });
        later.push({ t: t + 500, f: function () { if (drop.v) note('Warp scramble: ' + sn + ' → ' + drop.v.t.name, '255,175,95'); } });
        lock(drop.v, t);
        beacons.push({ kind: 'cyno', cov: DROP.covert !== false, p: sc.slice(), t0: t + 1100, t1: t + 60000, col: DROP.cynoCol || '190,150,255' });
        later.push({ t: t + 1100, f: function () { note('Covert cynosural field lit by ' + sn, '205,170,255'); } });
        drop.st = 'jump'; drop.at = t + 2600;
      } else if (drop.st === 'jump' && t > drop.at) {
        var lead = DROP.blops.filter(function (b) { return b.lead; }), rest = shuffle(DROP.blops.filter(function (b) { return !b.lead; }));
        var bl = lead.concat(rest).slice(0, 2 + (Math.random() < .5 ? 1 : 0));
        bl.forEach(function (ty, i) { later.push({ t: t + i * 550, f: function (tt) { var u = mkAlly(tt, roomyNear(sc, .05, .1, tt, [sc, drop.v.p]), ty, 'cyno'); u.drop = 1; u.hd = Math.atan2((drop.v.p[1] - u.p[1]) / ASP, drop.v.p[0] - u.p[0]); } }); });
        drop.st = 'bridge'; drop.at = t + bl.length * 550 + 1600;
      } else if (drop.st === 'bridge' && t > drop.at) {
        /* the bridge: a black ops back at the staging system opens a covert jump portal, and the gang comes through it,
           each landing on the cyno with the jump flash, then burning to the target */
        note('Covert bridge to the cyno', '150,200,255');
        var core = DROP.bridge.filter(function (b) { return b.always; }), oth = shuffle(DROP.bridge.filter(function (b) { return !b.always; }));
        core.concat(oth.slice(0, 3 + (Math.random() < .5 ? 1 : 0))).forEach(function (ty, i) {
          later.push({ t: t + 300 + i * 380, f: function (tt) { var u = mkAlly(tt, roomyNear(sc, .035, .075, tt, [sc]), ty, 'bridge'); u.drop = 1; if (drop.v && drop.v.alive) u.dest = roomyNear(drop.v.p, .06, .12, tt, [drop.v.p, sc]); } });
        });
        drop.st = 'kill'; drop.at = t + 30000;
      } else if (drop.st === 'kill' && (!drop.v.alive || t > drop.at)) {
        if (drop.v.alive) kill(drop.v, t);
        drop.st = 'exfil'; drop.at = t + 3000;
      } else if (drop.st === 'exfil' && t > drop.at) {
        /* out: the bombers cloak; the lead black ops opens a covert jump portal on grid and the recons go out through it;
           then the black ops jump out on their own drives; the scout cloaks and the cyno goes out */
        var mine2 = allies.filter(function (u) { return u.drop && u.alive; }), lead2 = mine2.filter(function (u) { return u.t.lead; })[0] || mine2.filter(function (u) { return u.t.cls === 'bs'; })[0];
        var pp = lead2 ? lead2.p.slice() : sc.slice(), nb = 0, nr = 0, nl = 0;
        if (lead2) { beacons.push({ kind: 'portal', p: pp, t0: t + 400, t1: t + 5300, col: '120,170,255' }); later.push({ t: t + 400, f: function () { note(lead2.t.name + ' opened a covert jump portal', '150,200,255'); } }); }
        mine2.forEach(function (u) {
          if (u.t.w === 'bomb') u.cloakAt = t + 500 + (nb++) * 220;
          else if (u === lead2) u.jumpAt = t + 5600;                                       // the portal's ship goes last
          else if (u.t.cls === 'bs') u.jumpAt = t + 4300 + (nl++) * 550;
          else if (u.how === 'decloak') u.cloakAt = t + 5200;
          else { u.dest = around(pp, .012); u.via = 1; u.jumpAt = t + 1700 + (nr++) * 420; }
        });
        if (mine2.some(function (u) { return u.t.w === 'bomb'; })) later.push({ t: t + 900, f: function () { note('Bombers cloaked', '150,200,255'); } });
        beacons.forEach(function (b2) { if (b2.kind === 'cyno') b2.t1 = Math.min(b2.t1, t + 6000); });
        drop.st = 'out'; drop.at = t + 5800;
      } else if (drop.st === 'out' && t > drop.at) {
        if (!drop.alt) part({ k: 'cloak', x: sc[0], y: sc[1], age: 0, life: 1000, s: .05 });                    // the scout cloaks again
        note('Hotdrop fleet gone', '150,200,255');
        drop.st = 'wait'; drop.next = t + between((DROP.gap || [5000, 9000])[0], (DROP.gap || [5000, 9000])[1]);
      }
    }
    function drawBeacons(t) {
      for (var i = beacons.length - 1; i >= 0; i--) {
        var c = beacons[i]; if (t > c.t1 + 900) { beacons.splice(i, 1); continue; } if (t < c.t0) continue;
        var a = Math.min(1, (t - c.t0) / 600) * Math.min(1, (c.t1 + 900 - t) / 900), p = SP(c.p[0], c.p[1]), R, k, an;
        gb.strokeStyle = 'rgb(' + c.col + ')';
        if (c.kind === 'cyno' && c.cov && FXC && FXC.ok) {
          /* the covert cyno as the game shows it (frames of the in-game effect): a white-blue star with its long horizontal
             flare and green wisps turning round it. A flash as it lights, and its light on everything near. */
          var ag = t - c.t0, Rc = LW * 62, gw = Math.min(1, .5 + ag / 1400), wc2 = Rc * 5.6 * gw, fi = ag / 120;
          if (ag < 700) blob(p[0], p[1], Rc * (1 + 2.5 * ag / 700), '200,225,255', .55 * (1 - ag / 700));
          blob(p[0], p[1], Rc * 2.2, '110,160,255', .08 * a);
          fxFrame(FXC, fi, true, p[0], p[1], wc2, wc2 / 2, .5, .5, a); fxFrame(FXC, fi, true, p[0], p[1], wc2, wc2 / 2, .5, .5, .5 * a);
        }
        else if (c.kind === 'portal' && FXP && FXP.ok) {
          /* the covert jump portal as the game shows it (frames of the in-game effect): a broad disc of blue energy and rings */
          var ap = t - c.t0, Rp = .06 * PX() * Math.min(1, .3 + ap / 600), wp = Rp * 3.1;
          blob(p[0], p[1], Rp * 1.6, '70,130,230', .18 * a);
          fxFrame(FXP, ap / 120, true, p[0], p[1], wp, wp * .8, .5, .5, a); fxFrame(FXP, ap / 120, true, p[0], p[1], wp, wp * .8, .5, .5, .7 * a);
        }
        else if (c.kind === 'cyno') {
          /* a cynosural field as EVE draws it: wisps of energy swirling round a glowing heart. A covert cyno (cov) is a
             white-blue star with fine blue rings, a long horizontal flare and green wisps; a standard cyno is an orange
             fireball inside blue wisps. */
          R = LW * (c.cov ? 62 : 72) * (.96 + .04 * Math.sin(t / 300)) * Math.min(1, (t - c.t0) / 700 + .2);
          if (!c.str) { c.str = []; for (k = 0; k < 18; k++) c.str.push([.45 + Math.random() * .7, Math.random() * 6.283, .5 + Math.random() * 1.4, Math.random() * 3.1, Math.random() < .5 ? 1 : -1, .25 + Math.random() * .75]); }
          var wc = c.cov ? '90,215,120' : '110,170,255', spin = t / 2600;
          c.str.forEach(function (s5) {
            var rr = R * s5[0] * (1 + .06 * Math.sin(t / 500 + s5[3])), a0 = s5[1] + spin * s5[4] * (1.3 - s5[0] * .5), tl = s5[3], ct = Math.cos(tl), st = Math.sin(tl);
            gb.beginPath();
            for (var q = 0; q <= 18; q++) { var u = q / 18, an2 = a0 + u * s5[2], wob = 1 + .12 * Math.sin(u * 9 + t / 400 + s5[3] * 5), x = Math.cos(an2) * rr * wob, y = Math.sin(an2) * rr * wob * .55, X = p[0] + x * ct - y * st, Y = p[1] + (x * st + y * ct) * .85; if (q) gb.lineTo(X, Y); else gb.moveTo(X, Y); }
            gb.strokeStyle = 'rgb(' + wc + ')'; gb.globalAlpha = .08 * a * s5[5]; gb.lineWidth = LW * 9; gb.stroke(); gb.globalAlpha = .17 * a * s5[5]; gb.lineWidth = LW * 3.2; gb.stroke(); gb.globalAlpha = .42 * a * s5[5]; gb.lineWidth = LW * .9; gb.stroke();
            for (var q6 = 0; q6 < 3; q6++) { var u6 = (q6 + .5) / 3, an6 = a0 + u6 * s5[2], x6 = Math.cos(an6) * rr, y6 = Math.sin(an6) * rr * .55; blob(p[0] + x6 * ct - y6 * st, p[1] + (x6 * st + y6 * ct) * .85, LW * 11, wc, .07 * a * s5[5]); } // cloudy, not neon
          });
          if (c.cov) {
            gb.strokeStyle = 'rgb(160,205,255)'; gb.lineWidth = LW;
            for (k = 0; k < 3; k++) { var rk = R * (.2 + .08 * k) * (1 + .05 * Math.sin(t / 200 + k)); gb.globalAlpha = .5 * a; gb.beginPath(); gb.ellipse(p[0], p[1], rk, rk * .8, 0, 0, 6.283); gb.stroke(); }
            var fl = R * 3.2 * (.9 + .1 * Math.sin(t / 130));
            line([p[0] - fl, p[1]], [p[0] + fl, p[1]], LW * 7, '120,170,255', .1 * a); line([p[0] - fl * .7, p[1]], [p[0] + fl * .7, p[1]], LW * 2.4, '170,210,255', .35 * a); line([p[0] - fl * .45, p[1]], [p[0] + fl * .45, p[1]], LW, '235,245,255', .9 * a);
            blob(p[0], p[1], R * .55, '120,170,255', .6 * a); blob(p[0], p[1], R * .2, '240,248,255', a);
          } else {
            blob(p[0], p[1], R * .78, '255,120,40', .55 * a); blob(p[0], p[1], R * .52, '255,190,90', .8 * a); blob(p[0], p[1], R * .25, '255,245,200', a);
          }
        } else {
          /* a jump portal: a broad disc of blue energy, broken rings turning in opposite directions, lightning crackling
             across it, a bright rim */
          R = .06 * PX() * Math.min(1, (t - c.t0) / 600);
          blob(p[0], p[1], R * 1.5, '70,130,230', .3 * a); blob(p[0], p[1], R * .8, '90,150,240', .2 * a);
          gb.strokeStyle = 'rgb(105,170,255)';
          for (k = 0; k < 6; k++) {
            var rr3 = R * (.3 + .14 * k), dir3 = k % 2 ? 1 : -1;
            gb.globalAlpha = (k === 4 ? .75 : .32) * a; gb.lineWidth = LW * (k === 4 ? 2.2 : 1);
            for (var j3 = 0; j3 < 7; j3++) { var s3 = j3 * .9 + dir3 * t / (1400 + k * 300); gb.beginPath(); gb.ellipse(p[0], p[1], rr3, rr3 * .62, 0, s3, s3 + .65); gb.stroke(); }
          }
          if (Math.random() < .4) part({ k: 'crawl', x: c.p[0] + (Math.random() - .5) * .05, y: c.p[1] + (Math.random() - .5) * .03 * ASP, age: 0, life: 260, s: .02, col: '120,180,255', at: -1e9 });
        }
      }
    }

    /* --- probe scanning (BAT.probes): eight probes launch and fly out to a formation round a signature; each scan they
       pulse and the result tightens, red to yellow to green, and the formation closes in; at 100% the site is named.
       Then they are recalled. Now and then the ship's directional scanner sweeps a cone across the sky. --- */
    var PROBE = BAT && BAT.probes, pr = { st: 'wait', next: 1200, flash: -1e9 }, probes = [], dscan = { next: 6000, t0: -1e9, a: 0 };
    var SCOL = ['255,80,70', '255,150,60', '255,215,80', '190,250,90', '120,255,120'];
    function probeTick(t) {
      if (!PROBE || !camZ) return;
      if (pr.st === 'wait' && t > pr.next) {
        var sig = (PROBE.zones && spacePoint(PROBE.zones)) || openPoint(t); if (!sig) { pr.next = t + 2000; return; }
        pr.sig = sig; pr.name = pick(PROBE.sites); pr.k = 0; pr.R = .08; pr.st = 'out'; pr.at = t + 2400; probes = [];
        for (var i = 0; i < 8; i++) { var lp = PROBE.from[i % PROBE.from.length]; probes.push({ x: lp[0], y: lp[1], px: lp[0], py: lp[1], a: i * .785 + .39, rr: i % 2 ? 1 : .6, go: t + i * 120 }); }
        PROBE.from.forEach(function (lp) { part({ k: 'flash', x: lp[0], y: lp[1], age: 0, life: 300, s: .008, col: '255,220,220' }); });
      } else if (pr.st === 'out' && t > pr.at) { pr.st = 'scan'; pr.at = t + 400; }
      else if (pr.st === 'scan' && t > pr.at) { pr.flash = t; pr.k++; pr.at = t + 1600; if (pr.k >= 5) { pr.st = 'found'; pr.at = t + 3800; note('Signature resolved: ' + pr.name, '130,255,130'); } else pr.R *= .66; }
      else if (pr.st === 'found' && t > pr.at) { pr.st = 'recall'; pr.at = t + 2600; }
      else if (pr.st === 'recall' && t > pr.at) { pr.st = 'wait'; pr.next = t + between(2500, 5000); probes = []; }
      if (t > dscan.next) { dscan.t0 = t; dscan.next = t + between(9000, 13000); dscan.a = Math.random() * 6.283; }
    }
    function drawProbes(t, dt) {
      if (!PROBE) return;
      var lw = LW, px = PX(), i;
      if (t - dscan.t0 < 1400) { // directional scan: a faint cone sweeping out from the ship
        var o = SP(PROBE.ship[0], PROBE.ship[1]), f = (t - dscan.t0) / 1400, Rd = Math.max(W, H) * .9 * f, a0 = dscan.a + f * .8, wd = .26;
        gb.globalAlpha = .1 * Math.sin(f * Math.PI); gb.fillStyle = 'rgb(255,190,190)';
        gb.beginPath(); gb.moveTo(o[0], o[1]); gb.arc(o[0], o[1], Rd, a0 - wd, a0 + wd); gb.closePath(); gb.fill();
        gb.globalAlpha = .35 * Math.sin(f * Math.PI); gb.strokeStyle = 'rgb(255,200,200)'; gb.lineWidth = lw; gb.beginPath(); gb.arc(o[0], o[1], Rd, a0 - wd, a0 + wd); gb.stroke();
      }
      if (!pr.sig || pr.st === 'wait') return;
      var sp = SP(pr.sig[0], pr.sig[1]), back = pr.st === 'recall';
      for (i = 0; i < probes.length; i++) {
        var q = probes[i]; if (t < q.go) continue;
        var des = back ? PROBE.from[0] : [pr.sig[0] + Math.cos(q.a) * pr.R * q.rr, pr.sig[1] + Math.sin(q.a) * pr.R * q.rr * ASP * .7];
        var dx = des[0] - q.x, dy = (des[1] - q.y) / ASP, dd = Math.hypot(dx, dy), stp = Math.min(dd, .0005 * dt);
        q.px = q.x; q.py = q.y; if (dd > 1e-6) { q.x += dx / dd * stp; q.y += dy / dd * stp * ASP; }
        if (back && dd < .006) continue;
        var pp = SP(q.x, q.y), tl = SP(q.x - (q.x - q.px) * 8, q.y - (q.y - q.py) * 8);
        line(tl, pp, lw * 1.2, '255,170,170', .45);
        drawShip(pp, LW * CLS.probe * 1.6, Math.atan2(dy, dx), 'probe', 1, '255,150,150', t);
        if (t - pr.flash < 600) { var ff = (t - pr.flash) / 600; gb.globalAlpha = .4 * (1 - ff); gb.strokeStyle = 'rgb(255,170,170)'; gb.lineWidth = lw; gb.beginPath(); gb.arc(pp[0], pp[1], pr.R * px * .9 * (.4 + .6 * ff), 0, 6.283); gb.stroke(); }
      }
      if (pr.st === 'scan' || pr.st === 'found' || back) { // the result: a sphere round the signature that shrinks as the scan tightens
        var k = Math.max(1, Math.min(5, pr.k)), col = SCOL[k - 1], rr = (pr.st === 'found' ? .006 : pr.R * .75) * px, aa = back ? Math.max(0, (pr.at - t) / 2600) : 1;
        if (pr.k > 0) {
          gb.globalAlpha = .55 * aa; gb.strokeStyle = 'rgb(' + col + ')'; gb.lineWidth = lw * 1.3; gb.beginPath(); gb.ellipse(sp[0], sp[1], rr, rr * .7, 0, 0, 6.283); gb.stroke();
          blob(sp[0], sp[1], rr * 1.1, col, .12 * aa);
        }
        if (pr.st === 'found' || back) {
          var dmd = lw * 6; gb.globalAlpha = .9 * aa; gb.strokeStyle = 'rgb(' + SCOL[4] + ')'; gb.lineWidth = lw * 1.4;
          gb.beginPath(); gb.moveTo(sp[0], sp[1] - dmd); gb.lineTo(sp[0] + dmd, sp[1]); gb.lineTo(sp[0], sp[1] + dmd); gb.lineTo(sp[0] - dmd, sp[1]); gb.closePath(); gb.stroke();
          blob(sp[0], sp[1], lw * 8, SCOL[4], .6 * aa);
          if (W > 700) label(sp, lw * 8, pr.name, 'Signature 100%', SCOL[4], .85 * aa);
        }
      }
    }

    /* --- an EVE-style notification log in the open margin: what is going on, reported the way the game would --- */
    var notes = [], nowT = 0, SCALE = (BAT && BAT.scale) || 1;
    function note(txt, col) {
      if (!BAT || !txt || BAT.log === false) return;
      for (var i = notes.length - 1; i >= 0 && nowT - notes[i].t < 1500; i--) if (notes[i].txt === txt) return;
      var d = new Date(), z2 = function (n) { return ('0' + n).slice(-2); };
      notes.push({ txt: txt, col: col || '210,220,235', t: nowT, ts: '[ ' + z2(d.getUTCHours()) + ':' + z2(d.getUTCMinutes()) + ':' + z2(d.getUTCSeconds()) + ' ]' });
      if (notes.length > 8) notes.shift();
    }
    var lspot = { at: -1e9, p: null };
    function logSpot(t, wd, ht, right) { // a box between the panels big enough for the log, nearest the top on the preferred side
      if (t - lspot.at < 1500) return lspot.p;
      var r = covers(t), best = null, bs = 1e9, busy = [];                    // keep clear of the ships and the cyno: the log must not hide the fight
      hostiles.forEach(function (h) { if (h.alive && !h.art) busy.push(SP(h.p[0], h.p[1])); });
      allies.forEach(function (u) { if (u.alive) busy.push(SP(u.p[0], u.p[1])); });
      beacons.forEach(function (b2) { busy.push(SP(b2.p[0], b2.p[1])); });
      if (DROP && DROP.scout) busy.push(SP(DROP.scout[0], DROP.scout[1]));
      for (var y = 70; y + ht < H - 8; y += 20) for (var x = 8; x + wd < W - 8; x += 20) {
        var ok = true; for (var i = 0; i < r.length && ok; i++) if (!(x + wd < r[i][0] - 6 || x > r[i][2] + 6 || y + ht < r[i][1] - 6 || y > r[i][3] + 6)) ok = false;
        if (!ok) continue;
        var hit = 0; for (var j = 0; j < busy.length; j++) if (busy[j][0] > x - 40 && busy[j][0] < x + wd + 40 && busy[j][1] > y - 40 && busy[j][1] < y + ht + 40) hit++;
        var sc = y + ((right ? x < W / 2 : x > W / 2) ? 400 : 0) + hit * 900; if (sc < bs) { bs = sc; best = [x, y]; }
      }
      lspot = { at: t, p: best }; return best;
    }
    function drawLog(t) {
      notes = notes.filter(function (n) { return t - n.t < 14000; });
      if (!notes.length || W <= 900) return;
      var g = gutters(t), wd = 262, right = (BAT.logSide !== undefined ? BAT.logSide : FOEX) < .5, lh = 15, ht = 20 + notes.length * lh, x, y = 78;
      if ((right ? g.r : g.l) < wd + 24) right = !right;
      if ((right ? g.r : g.l) >= wd + 24) x = right ? W - g.r + (g.r - wd) / 2 : (g.l - wd) / 2;
      else { var spot = logSpot(t, wd, 20 + 8 * lh, right); if (!spot) return; x = spot[0]; y = spot[1]; }
      gb.globalCompositeOperation = 'source-over'; gb.textBaseline = 'top'; gb.textAlign = 'left';
      gb.globalAlpha = .55; gb.fillStyle = 'rgb(5,7,11)'; gb.fillRect(x, y, wd, ht);
      gb.globalAlpha = .35; gb.strokeStyle = 'rgb(120,140,170)'; gb.lineWidth = 1; gb.strokeRect(x + .5, y + .5, wd - 1, ht - 1);
      gb.globalAlpha = .55; gb.fillStyle = 'rgb(170,185,205)'; gb.font = '600 9px ' + FONT; gb.fillText('NOTIFICATIONS', x + 7, y + 5);
      gb.font = '400 10px ' + FONT;
      notes.forEach(function (n, i) {
        var al = Math.min(1, (t - n.t) / 250) * Math.min(1, (14000 - (t - n.t)) / 1200), yy = y + 18 + i * lh, tw = gb.measureText(n.ts).width, txt = n.txt, room = wd - 16 - tw - 6;
        while (txt.length > 4 && gb.measureText(txt).width > room) txt = txt.slice(0, -2);
        if (txt !== n.txt) txt = txt.slice(0, -1) + '…';
        gb.globalAlpha = .6 * al; gb.fillStyle = 'rgb(140,150,165)'; gb.fillText(n.ts, x + 7, yy);
        gb.globalAlpha = al; gb.fillStyle = 'rgb(' + n.col + ')'; gb.fillText(txt, x + 13 + tw, yy);
      });
      gb.globalCompositeOperation = 'lighter';
    }
    function drawWreck(o, px, lw) { // the wreck: the hull broken in two, drifting slowly apart, torn edges cooling from orange to dark
      var RW = o.nm ? REND[o.nm] : null;
      if (RW && RW.dark) { // the ship's own render, burnt dark, in two halves
        var opw = SP(o.x, o.y), fw = o.age / o.life, Lw3 = o.L * px, wf3 = Math.min(1, (o.life - o.age) / 1500) * Math.min(1, o.age / 250), cool3 = Math.max(0, 1 - o.age / 4500);
        var ps3 = rendPose(o.hd), sz3 = shipPx(Lw3), sc3 = sz3 / Math.max(RW.dark.width, RW.dark.height), w3 = RW.dark.width * sc3, h3 = RW.dark.height * sc3, nx3 = Math.cos(NOSE), ny3 = Math.sin(NOSE);
        if (!o.emb) { o.emb = []; for (var e3 = 0; e3 < 5; e3++) o.emb.push([(Math.random() - .5) * .5, Math.random() < .5 ? -1 : 1, .5 + Math.random() * .5]); }
        for (var sd2 = -1; sd2 <= 1; sd2 += 2) { // the two halves drift apart along the hull and turn slowly
          var sep2 = sz3 * (.03 + .09 * fw) * sd2;
          gb.save(); gb.translate(opw[0] + Math.cos(ps3.hd) * sep2, opw[1] + Math.sin(ps3.hd) * sep2); gb.rotate(ps3.rot + sd2 * (.04 + o.age * .000018)); if (ps3.mir) gb.scale(-1, 1);
          gb.save(); gb.rotate(NOSE); gb.beginPath(); gb.rect(sd2 > 0 ? 0 : -sz3 * 2, -sz3 * 2, sz3 * 2, sz3 * 4); gb.restore(); gb.clip(); // cut across the hull
          gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = .95 * wf3; gb.drawImage(RW.dark, -w3 / 2, -h3 / 2, w3, h3);
          gb.globalCompositeOperation = 'lighter';
          o.emb.forEach(function (m3) { if (m3[1] !== sd2) return; var ex3 = -ny3 * m3[0] * sz3, ey3 = nx3 * m3[0] * sz3; // embers along the break, cooling
            blob(ex3, ey3, sz3 * .07 * m3[2], '255,120,45', .8 * cool3 * wf3 * (.6 + .4 * Math.sin(o.age / 90 + m3[0] * 20))); blob(ex3, ey3, sz3 * .02, '255,220,160', .9 * cool3 * wf3); });
          gb.restore();
        }
        return;
      }
      var op = SP(o.x, o.y), f = o.age / o.life, hp0 = HULLS[HULLOF[o.race] || o.race] || HULLS.generic, Lw2 = o.L * px, wf2 = Math.min(1, (o.life - o.age) / 1500) * Math.min(1, o.age / 250), cool = Math.max(0, 1 - o.age / 4500);
      for (var sd = -1; sd <= 1; sd += 2) {
        var sep = Lw2 * (.05 + .12 * f) * sd, rot = o.hd + sd * (.05 + o.age * .00002);
        gb.save(); gb.translate(op[0] + Math.cos(o.hd) * sep, op[1] + Math.sin(o.hd) * sep); gb.rotate(rot);
        gb.beginPath(); gb.rect(sd > 0 ? 0 : -Lw2, -Lw2, Lw2, Lw2 * 2); gb.clip();
        gb.beginPath(); for (var q = 0; q < hp0.length; q++) { var vx = hp0[q][0] * Lw2, vy = hp0[q][1] * Lw2; if (q) gb.lineTo(vx, vy); else gb.moveTo(vx, vy); } gb.closePath();
        gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = .82 * wf2; gb.fillStyle = 'rgb(20,18,18)'; gb.fill();
        gb.globalCompositeOperation = 'lighter'; gb.globalAlpha = (.14 + .35 * cool) * wf2; gb.strokeStyle = 'rgb(' + (cool > .25 ? '255,130,60' : '150,140,135') + ')'; gb.lineWidth = Math.max(.7, lw * .8); gb.stroke();
        gb.globalAlpha = .85 * cool * wf2 * (.7 + .3 * Math.sin(o.age / 70 + sd)); gb.strokeStyle = 'rgb(255,150,70)'; gb.lineWidth = lw * 1.4;
        gb.beginPath(); gb.moveTo(0, -Lw2 * .14); gb.lineTo(sd * Lw2 * .02, 0); gb.lineTo(0, Lw2 * .14); gb.stroke();
        gb.restore();
      }
    }
    function battle(t, dt) {
      if (!BAT) return;
      if (BAT.pace) PACE = BAT.pace;
      nowT = t;
      gb.setTransform(bdpr, 0, 0, bdpr, 0, 0); gb.globalAlpha = 1; gb.globalCompositeOperation = 'source-over';
      gb.clearRect(0, 0, W, H); gb.imageSmoothingQuality = 'high';
      var px = PX(), lw = LW = Math.max(1, px / 1700), i, s, f, a, p0, p1;
      lbls = [];
      if (!madeMargin && camZ && HM) marginShips(t);
      dropTick(t); probeTick(t);
      for (i = later.length - 1; i >= 0; i--) if (t >= later[i].t) { var L0 = later[i]; later.splice(i, 1); L0.f(t); }
      /* schedule */
      groups.forEach(function (gr) {
        if (gr.dr || gr.bub) return;
        if (t >= gr.next) { fire(gr, t); gr.next = t + between(gr.c.gap[0], gr.c.gap[1]) * (lite ? 2 : 1); }
      });
      if (REP && t > repIdle) { repCycle(pick(seen(REP.at)), t); repIdle = t + between(6000, 11000); } // repairers tick over now and then anyway
      /* smoke first (normal blending), then light (additive) */
      for (i = 0; i < parts.length; i++) {
        var q = parts[i]; if (q.k !== 'smoke') continue;
        f = q.age / q.life; var pp = SP(q.x, q.y);
        blob(pp[0], pp[1], q.s * px * (.6 + f), q.col, .22 * (1 - f) * Math.min(1, f * 6));
      }
      for (i = 0; i < parts.length; i++) if (parts[i].k === 'wreck') drawWreck(parts[i], px, lw);
      gb.globalCompositeOperation = 'lighter'; gb.lineCap = 'round';
      drawBeacons(t); drawTags(t); drawHostiles(t, dt); drawAllies(t, dt); drawProbes(t, dt);
      for (i = shots.length - 1; i >= 0; i--) {
        s = shots[i]; var age = t - s.t0;
        if (age < 0) continue;
        if (s.src) s.p0 = s.src.p ? s.src.p.slice() : [s.src.x, s.src.y]; // beams stay on the drone or ship as it moves
        if (age > s.dur) {
          if (s.w === 'missile') { warhead(s.p1, s.c.big ? .02 : s.c.small ? .009 : .013, s.c.warhead || 'inferno'); land(s, t); }
          else if (s.w === 'bomb') { // the bomb goes off: a blast sphere that hits every hostile inside it
            part({ k: 'flash', x: s.p1[0], y: s.p1[1], age: 0, life: 500, s: .03, col: '255,255,255' }); part({ k: 'shell', x: s.p1[0], y: s.p1[1], age: 0, life: 900, s: .07, col: s.c.col }); part({ k: 'ring', x: s.p1[0], y: s.p1[1], age: 0, life: 900, s: .09, col: s.c.col, a: .35 });
            hostiles.forEach(function (hh) { if (live(hh, t) && Math.hypot(hh.p[0] - s.p1[0], (hh.p[1] - s.p1[1]) / ASP) < .08) damage(hh, s.c.dmg || DMG.bomb, { p0: s.p0, p1: hh.p, w: 'bomb', c: s.c }, t, 1); });
          }
          else if (s.w === 'shell') { boom(s.p1, .012, '255,180,100'); land(s, t); }
          else if (s.w === 'rail' || s.w === 'bolt' || s.w === 'auto') { if (s.foe || s.own) land(s, t); else part({ k: 'flash', x: s.p1[0], y: s.p1[1], age: 0, life: 200, s: .008, col: s.c.col }); }
          else if (s.w === 'ramp' && !s.src) boom(s.p1, .014, s.c.col);                                // the disintegrator's last flare
          else if (s.w === 'neut' && s.c.feed && REP) repCycle(repNear(s.p0) || s.p0, t);              // the drained energy feeds the attacker's own repairer
          shots.splice(i, 1); continue;
        }
        f = age / s.dur; p0 = SP(s.p0[0], s.p0[1]); p1 = SP(s.p1[0], s.p1[1]);
        if (s.w === 'beam' || s.w === 'pulse' || s.w === 'dlaser') {
          a = Math.min(1, age / 90) * Math.min(1, (s.dur - age) / (s.w === 'dlaser' ? 90 : 180)) * (.85 + .15 * Math.sin(age / 23));
          if (s.w === 'pulse' && (age % 250) > 150) continue;
          var sweep = SP(s.p1[0] + Math.sin(age / 400 + s.sw) * .006, s.p1[1] + Math.cos(age / 330 + s.sw) * .006 * ASP), w = (s.c.width || 1) * lw;
          var dxl = sweep[0] - p0[0], dyl = sweep[1] - p0[1], Ll = Math.hypot(dxl, dyl) || 1, nxl = -dyl / Ll, nyl = dxl / Ll, ns = s.w === 'dlaser' ? 1 : 3, gp = w * 1.8;
          for (var k8 = 0; k8 < ns; k8++) { // EVE's turret lasers: thin parallel strands, close at the muzzle, spread a little at the target
            var o8 = (k8 - (ns - 1) / 2) * gp, q0 = [p0[0] + nxl * o8 * .25, p0[1] + nyl * o8 * .25], q1 = [sweep[0] + nxl * o8, sweep[1] + nyl * o8];
            line(q0, q1, w * 2.8, s.c.col, .15 * a); line(q0, q1, w * .85, s.c.core, .9 * a);
          }
          blob(p0[0], p0[1], w * (s.w === 'pulse' ? 9 : 6), s.c.col, .75 * a); blob(sweep[0], sweep[1], w * 7, s.c.col, .7 * a); blob(sweep[0], sweep[1], w * 2.2, '255,255,255', .9 * a);
          if (Math.random() < .35) sparks([s.p1[0], s.p1[1]], 1, s.c.col);
          tick(s, age, t, s.w === 'dlaser' ? 140 : 240);
        } else if (s.w === 'neut' || s.w === 'damp') {
          a = Math.min(1, age / 200) * Math.min(1, (s.dur - age) / 250);
          if (s.foe && (!s.foe.alive || s.foe.dying)) s.dur = Math.min(s.dur, age + 250);
          var dxn = p1[0] - p0[0], dyn = p1[1] - p0[1], Ln = Math.hypot(dxn, dyn) || 1, nxn = -dyn / Ln, nyn = dxn / Ln;
          if (s.w === 'neut' && s.c.feed) {
            /* nosferatu: two thin red strands braided round each other, tightest at the ship, widest at the target; the
               drained energy runs back along them to the attacker */
            for (var k12 = 0; k12 < 2; k12++) {
              gb.beginPath();
              for (var qn = 0; qn <= 32; qn++) { var un = qn / 32, on = Math.sin(un * 18 - age / 55 + k12 * Math.PI) * lw * (1 + 4 * un), xn = p0[0] + dxn * un + nxn * on, yn = p0[1] + dyn * un + nyn * on; if (qn) gb.lineTo(xn, yn); else gb.moveTo(xn, yn); }
              gb.strokeStyle = 'rgb(255,60,55)'; gb.globalAlpha = .22 * a; gb.lineWidth = lw * 3; gb.stroke(); gb.globalAlpha = .85 * a; gb.lineWidth = lw * .9; gb.stroke();
            }
            for (var q2 = 0; q2 < 3; q2++) { var bp = lerp(p0, p1, 1 - ((age / 800 + q2 / 3) % 1)); blob(bp[0], bp[1], lw * 4, '255,80,70', .7 * a); }
            blob(p1[0], p1[1], lw * 7, '255,60,50', .45 * a);
          } else if (s.w === 'neut') {
            /* energy neutraliser: fine white-pink strands from the ship that flare into pink and red streaks at the target */
            if (!s.jag || t - s.at > 70) { s.at = t; s.jag = [0, 1, 2].map(function () { var g = []; for (var q1 = 0; q1 <= 10; q1++) { var u1 = q1 / 10, j1 = (q1 && q1 < 10) ? (Math.random() - .5) * lw * 6 * u1 : 0; g.push([p0[0] + dxn * u1 + nxn * j1, p0[1] + dyn * u1 + nyn * j1]); } return g; }); s.str = .5 + .5 * Math.random();
              s.stk = []; for (var q3 = 0; q3 < 5; q3++) s.stk.push([.75 + Math.random() * .25, (Math.random() - .5) * lw * 12, lw * (6 + Math.random() * 14), Math.random() < .5 ? '255,90,160' : '255,140,90']); }
            s.jag.forEach(function (g) { gb.beginPath(); for (var q1 = 0; q1 < g.length; q1++) { if (q1) gb.lineTo(g[q1][0], g[q1][1]); else gb.moveTo(g[q1][0], g[q1][1]); }
              gb.strokeStyle = 'rgb(255,120,200)'; gb.globalAlpha = .2 * a * s.str; gb.lineWidth = lw * 2.6; gb.stroke(); gb.strokeStyle = 'rgb(255,215,240)'; gb.globalAlpha = .75 * a * s.str; gb.lineWidth = lw * .7; gb.stroke(); });
            s.stk.forEach(function (k13) { var c13 = lerp(p0, p1, k13[0]), ux = dxn / Ln, uy = dyn / Ln, cx = c13[0] + nxn * k13[1], cy = c13[1] + nyn * k13[1]; line([cx - ux * k13[2], cy - uy * k13[2]], [cx, cy], lw * 1.6, k13[3], .7 * a * s.str); });
            blob(p1[0], p1[1], lw * 8, '255,100,170', .5 * a * s.str);
          } else {
            /* sensor dampener: a thin pale-blue beam with bright dashes running out along it, a glow at the ship */
            line(p0, p1, lw * 2.2, '150,190,255', .12 * a); line(p0, p1, lw * .6, '210,230,255', .5 * a);
            for (var qd = 0; qd < 7; qd++) { var ud = (age / 900 + qd / 7) % 1, da = lerp(p0, p1, ud), db = lerp(p0, p1, Math.min(1, ud + .025)); line(da, db, lw * 1.6, '225,240,255', .85 * a * Math.sin(ud * Math.PI)); }
            blob(p0[0], p0[1], lw * 7, '170,205,255', .6 * a); blob(p1[0], p1[1], lw * 4, '200,220,255', .35 * a);
          }
        } else if (s.w === 'ramp') {
          /* Triglavian disintegrator: thin at first, thicker and hotter the longer it holds on one target */
          var fr = age / s.dur, wr = (s.c.width || 1) * lw * (.35 + 1.9 * fr * fr), sw2 = SP(s.p1[0] + Math.sin(age / 500 + s.sw) * .004, s.p1[1] + Math.cos(age / 410 + s.sw) * .004 * ASP);
          a = Math.min(1, age / 150) * Math.min(1, (s.dur - age) / 200);
          line(p0, sw2, wr * 5, s.c.col, .18 * a); line(p0, sw2, wr * 2.2, s.c.col, .5 * a); line(p0, sw2, wr, s.c.core, a * (.8 + .2 * Math.sin(age / 31)));
          blob(p0[0], p0[1], wr * 6, s.c.col, .8 * a); blob(sw2[0], sw2[1], wr * (6 + 6 * fr), s.c.col, .9 * a);
          if (Math.random() < .2 + .5 * fr) sparks([s.p1[0], s.p1[1]], 1, s.c.col);
          tick(s, age, t, 260, .5 + 1.5 * fr);
        } else if (s.w === 'mine') {
          /* mining laser on an asteroid: a steady beam, ore dust drifting back towards the ship */
          a = Math.min(1, age / 300) * Math.min(1, (s.dur - age) / 300) * (.8 + .2 * Math.sin(age / 47));
          var wm = (s.c.width || 1.6) * lw;
          line(p0, p1, wm * 4, s.c.col, .2 * a); line(p0, p1, wm * 1.6, s.c.col, .6 * a); line(p0, p1, wm * .7, s.c.core || '255,255,240', a);
          blob(p1[0], p1[1], wm * 8, s.c.col, .8 * a);
          if (s.c.crit && age > 300 && Math.random() < .012) { // a critical mining hit: a golden burst and a chunk of ore flying back to the ship
            part({ k: 'flash', x: s.p1[0], y: s.p1[1], age: 0, life: 420, s: .014, col: '255,225,140' }); part({ k: 'ring', x: s.p1[0], y: s.p1[1], age: 0, life: 520, s: .025, col: '255,215,120' }); sparks(s.p1, lite ? 4 : 9, '255,220,130', .00016);
            part({ k: 'chunk', x: s.p1[0], y: s.p1[1], vx: (s.p0[0] - s.p1[0]) / 1500, vy: (s.p0[1] - s.p1[1]) / 1500, age: 0, life: 1500, col: '255,210,150' });
          }
          if (s.c.prism && Math.random() < .05) part({ k: 'prism', x: s.p1[0] + (Math.random() - .5) * .03, y: s.p1[1] + (Math.random() - .5) * .03 * ASP, age: 0, life: 900, h0: Math.random() * 360 });
          if (age - s.tick > 120) { s.tick = age; var ang = Math.random() * 6.283; part({ k: 'spark', x: s.p1[0], y: s.p1[1], vx: Math.cos(ang) * .00003 + (s.p0[0] - s.p1[0]) * .00025, vy: Math.sin(ang) * .00003 * ASP + (s.p0[1] - s.p1[1]) * .00025, age: 0, life: 900 + Math.random() * 600, col: s.c.dust || '230,190,120' }); }
        } else if (s.w === 'rep') {
          /* remote repair, as EVE draws it: a shield transporter is a blue star-burst at the ship and a beam with a cone of
             blue rings running down it to the target; a remote armour repairer is a green and orange cone, a cyclone that
             widens towards the target. The friend's shield or armour takes the repair once a cycle. */
          a = Math.min(1, age / 250) * Math.min(1, (s.dur - age) / 300);
          var dxr = p1[0] - p0[0], dyr = p1[1] - p0[1], Lr = Math.hypot(dxr, dyr) || 1, nxr = -dyr / Lr, nyr = dxr / Lr, angr = Math.atan2(dyr, dxr);
          if ((s.c.kind || 'shield') === 'shield') {
            /* shield transporter: a thin blue beam with bright spindles of energy running down it, a cone of small blue
               rings closing on the target, a soft glow on its shield */
            var bc = '100,175,255';
            line(p0, p1, lw * 2.6, bc, .12 * a); line(p0, p1, lw * .7, '200,230,255', .6 * a);
            for (var q3 = 0; q3 < 4; q3++) { var u3 = (age / 700 + q3 / 4) % 1, ra = lerp(p0, p1, u3), rb = lerp(p0, p1, Math.min(1, u3 + .07)), e3 = Math.sin(u3 * Math.PI);
              line(ra, rb, lw * 3.2, bc, .45 * a * e3); line(ra, rb, lw * 1.2, '230,245,255', .9 * a * e3); }
            gb.strokeStyle = 'rgb(' + bc + ')'; gb.lineWidth = lw;
            for (var q5 = 0; q5 < 3; q5++) { var u5 = .72 + ((age / 900 + q5 / 3) % 1) * .28, rc5 = lerp(p0, p1, u5), cr = lw * (2 + 7 * (u5 - .72) / .28); gb.globalAlpha = .45 * a; gb.beginPath(); gb.ellipse(rc5[0], rc5[1], cr * .3, cr, angr, 0, 6.283); gb.stroke(); }
            blob(p0[0], p0[1], lw * 5, bc, .5 * a); blob(p1[0], p1[1], lw * 10, bc, .35 * a * (.7 + .3 * Math.sin(age / 200)));
          } else {
            /* remote armour repairer: a faint thread, green where it leaves the repairing ship, and gold nanite dust
               streaming along it to the target */
            line(p0, p1, lw * .7, '235,215,170', .35 * a);
            line(p0, lerp(p0, p1, .22), lw * 1.8, '120,255,150', .55 * a * (.7 + .3 * Math.sin(age / 120)));
            for (var q6 = 0; q6 < 6; q6++) { var u6 = (age / 1000 + q6 / 6) % 1, da = lerp(p0, p1, u6), db = lerp(p0, p1, Math.min(1, u6 + .035)); line(da, db, lw * 1.5, '255,185,90', .75 * a * Math.sin(u6 * Math.PI)); }
            if (age - (s.dz || 0) > 70) { s.dz = age; var uz = .3 + Math.random() * .7, pz = lerp(s.p0, s.p1, uz); part({ k: 'spark', x: pz[0], y: pz[1] + (Math.random() - .5) * .006, vx: (s.p1[0] - s.p0[0]) * .00015, vy: (s.p1[1] - s.p0[1]) * .00015, age: 0, life: 600, col: '255,175,85' }); }
            blob(p1[0], p1[1], lw * 9, '255,170,80', .35 * a * (.7 + .3 * Math.sin(age / 180)));
          }
          if (s.c.kind && age > 400 && age - s.tick > 1200) { s.tick = age; repCycle(s.p1, t, s.c.kind, s.c.plus || s.c.col, .85); }
          if (s.heal) { if (!s.heal.alive || s.heal.dying) s.dur = Math.min(s.dur, age + 300); else if (s.c.kind === 'shield' || s.heal.sh > 0) s.heal.sh = Math.min(1, s.heal.sh + dt * .00012); else s.heal.ar = Math.min(1, s.heal.ar + dt * .0001); }
        } else if (s.w === 'lance') {
          /* Drifter lance: it charges (light gathers at the emitter), then one huge beam */
          var ch = s.c.charge || .4, fl = age / s.dur;
          if (fl < ch) {
            var cf = fl / ch; blob(p0[0], p0[1], lw * (8 + 30 * cf), s.c.col, .4 + .6 * cf); blob(p0[0], p0[1], lw * (3 + 8 * cf), '255,255,255', cf);
            if (Math.random() < .5) { var a2 = Math.random() * 6.283, rr = .03 * (1 - cf); part({ k: 'spark', x: s.p0[0] + Math.cos(a2) * rr, y: s.p0[1] + Math.sin(a2) * rr * ASP, vx: -Math.cos(a2) * .00004, vy: -Math.sin(a2) * .00004 * ASP, age: 0, life: 400, col: s.c.col }); }
          } else {
            if (!s.fired) { s.fired = true; boom(s.p1, .03, s.c.col); part({ k: 'ring', x: s.p0[0], y: s.p0[1], age: 0, life: 900, s: .06, col: s.c.col }); land(s, t); }
            var fz = (fl - ch) / (1 - ch), wl = s.c.width * lw * (1 + .25 * Math.sin(age / 17));
            a = Math.min(1, fz * 12) * (1 - fz);
            line(p0, p1, wl * 7, s.c.col, .18 * a); line(p0, p1, wl * 3, s.c.col, .55 * a); line(p0, p1, wl, s.c.core || '255,255,255', a);
            blob(p0[0], p0[1], wl * 10, s.c.col, a); blob(p1[0], p1[1], wl * 12, s.c.col, a);
            if (Math.random() < .6) sparks([s.p1[0], s.p1[1]], 2, s.c.col, .0003);
          }
        } else if (s.w === 'arc') {
          /* vorton projector: jagged lightning, re-drawn every few frames, jumping from target to target */
          if (t - s.at > 45) {
            s.at = t; s.jag = [];
            for (var q4 = 0; q4 < s.pts.length - 1; q4++) {
              var A0 = SP(s.pts[q4][0], s.pts[q4][1]), A1 = SP(s.pts[q4 + 1][0], s.pts[q4 + 1][1]), seg = [], jg = s.c.small ? 12 : 26;
              for (var q5 = 0; q5 <= 9; q5++) { var u5 = q5 / 9, j5 = (q5 && q5 < 9) ? (Math.random() - .5) * lw * jg : 0; seg.push([A0[0] + (A1[0] - A0[0]) * u5 + j5, A0[1] + (A1[1] - A0[1]) * u5 - j5 * .6]); }
              s.jag.push(seg);
            }
          }
          a = 1 - f;
          for (var q6 = 0; q6 < s.jag.length; q6++) {
            var sg = s.jag[q6], aa = a * (q6 ? .7 : 1), e2 = sg[sg.length - 1], wa = s.c.small ? .55 : 1;
            gb.beginPath(); for (var q7 = 0; q7 < sg.length; q7++) { if (q7) gb.lineTo(sg[q7][0], sg[q7][1]); else gb.moveTo(sg[q7][0], sg[q7][1]); }
            gb.globalAlpha = .3 * aa; gb.strokeStyle = 'rgb(' + s.c.col + ')'; gb.lineWidth = lw * 5 * wa; gb.stroke();
            gb.globalAlpha = aa; gb.strokeStyle = 'rgb(' + (s.c.core || '255,255,255') + ')'; gb.lineWidth = lw * 1.3 * wa; gb.stroke();
            blob(e2[0], e2[1], lw * 10 * wa, s.c.col, aa);
          }
          if (!s.hitDone) {
            s.hitDone = true;
            for (var q8 = 1; q8 < s.pts.length; q8++) {
              var leg = { w: 'arc', p0: s.pts[q8 - 1], p1: s.pts[q8], c: s.c, own: s.own, foe: s.foes ? s.foes[q8 - 1] : null };
              if (leg.own || leg.foe) land(leg, t); else impact(leg.p1, 'arc', 'armor', leg.p0, s.c, null, .7);
            }
          }
        } else if (s.w === 'tractor' || s.w === 'salvage') {
          a = Math.min(1, age / 300) * Math.min(1, (s.dur - age) / 300);
          if (s.wk) { s.p1 = [s.wk.x, s.wk.y]; p1 = SP(s.p1[0], s.p1[1]); }
          var dxt = p1[0] - p0[0], dyt = p1[1] - p0[1], Lt = Math.hypot(dxt, dyt) || 1, nxt = -dyt / Lt, nyt = dxt / Lt;
          if (s.w === 'tractor') { // a bright cyan cone, narrow at the ship and wide at the wreck, light streaming in along it
            var wt = lw * 11, tc = '80,205,255';
            gb.globalAlpha = .12 * a; gb.fillStyle = 'rgb(' + tc + ')'; gb.beginPath(); gb.moveTo(p0[0] + nxt * lw, p0[1] + nyt * lw); gb.lineTo(p1[0] + nxt * wt, p1[1] + nyt * wt); gb.lineTo(p1[0] - nxt * wt, p1[1] - nyt * wt); gb.lineTo(p0[0] - nxt * lw, p0[1] - nyt * lw); gb.closePath(); gb.fill();
            for (var k16 = -3; k16 <= 3; k16++) { var o16 = k16 / 3 * (.85 + .15 * Math.sin(age / 80 + k16 * 2)); line(p0, [p1[0] + nxt * wt * o16, p1[1] + nyt * wt * o16], lw * .8, '150,230,255', (.25 + .2 * Math.sin(age / 60 + k16)) * a); }
            for (var q16 = 0; q16 < 5; q16++) { var u16 = 1 - ((age / 900 + q16 / 5) % 1), c16 = lerp(p0, p1, u16), w16 = wt * u16; line([c16[0] + nxt * w16, c16[1] + nyt * w16], [c16[0] - nxt * w16, c16[1] - nyt * w16], lw * 1.2, '190,245,255', .45 * a * Math.sin(u16 * Math.PI)); }
            blob(p1[0], p1[1], wt * 1.3, tc, .3 * a); blob(p0[0], p0[1], lw * 5, '190,240,255', .7 * a);
            if (age > 300 && !s.noted) { s.noted = 1; note('Tractor beam on a wreck', '170,220,255'); }
          } else { // salvager: a thin white beam with bright segments running out, sparks where it cuts the wreck
            line(p0, p1, lw * 2, '170,210,255', .15 * a); line(p0, p1, lw * .6, '235,245,255', .65 * a);
            for (var q17 = 0; q17 < 6; q17++) { var u17 = (age / 700 + q17 / 6) % 1, sa = lerp(p0, p1, u17), sb = lerp(p0, p1, Math.min(1, u17 + .03)); line(sa, sb, lw * 1.8, '245,250,255', .9 * a * Math.sin(u17 * Math.PI)); }
            if (age - s.tick > 90) { s.tick = age; sparks(s.p1, 2, Math.random() < .5 ? '255,220,160' : '220,235,255', .00009); }
            blob(p1[0], p1[1], lw * 7, '230,240,255', .5 * a * (.7 + .3 * Math.random()));
          }
        } else if (s.w === 'shipscan') { // ship scanner: a long streaky blue cone of light swept over the target
          a = Math.min(1, age / 250) * Math.min(1, (s.dur - age) / 400);
          var dxs = p1[0] - p0[0], dys = p1[1] - p0[1], Ls = Math.hypot(dxs, dys) || 1, nxs = -dys / Ls, nys = dxs / Ls;
          for (var k17 = 0; k17 < 9; k17++) { var o17 = (k17 / 8 - .5) * lw * 14, j17 = Math.sin(age / 50 + k17 * 3) * lw * 2, u0 = .1 + .25 * ((k17 * 37) % 9) / 9;
            line(lerp(p0, p1, u0), [p1[0] + nxs * (o17 + j17), p1[1] + nys * (o17 + j17)], lw * (k17 % 3 ? .7 : 1.4), k17 % 2 ? '120,180,255' : '200,225,255', (.35 + .3 * Math.sin(age / 70 + k17)) * a); }
          blob(p0[0], p0[1], lw * 6, '150,200,255', .6 * a); blob(p1[0], p1[1], lw * 12, '120,180,255', .25 * a);
        } else if (s.w === 'web') {
          /* stasis webifier: no beam between the ships; a wide, pale whirlpool of distorted space round the webbed target,
             its rings slowly turning */
          a = Math.min(1, age / 250) * Math.min(1, (s.dur - age) / 300);
          if (s.foe && (!s.foe.alive || s.foe.dying)) s.dur = Math.min(s.dur, age + 300);
          var Rw = lw * 30; blob(p1[0], p1[1], Rw, '185,200,228', .2 * a); blob(p1[0], p1[1], Rw * .5, '215,225,245', .12 * a);
          gb.strokeStyle = 'rgb(205,218,242)';
          for (var q9 = 0; q9 < 6; q9++) { var rw = Rw * (.25 + .13 * q9), ph = age / (900 + q9 * 220) * (q9 % 2 ? -1 : 1); gb.globalAlpha = .32 * a * (1 - q9 / 7); gb.lineWidth = lw * .9; gb.beginPath(); gb.ellipse(p1[0], p1[1], rw, rw * .6, 0, ph, ph + 4.6); gb.stroke(); }
        } else if (s.w === 'point') {
          a = Math.min(1, age / 200) * Math.min(1, (s.dur - age) / 250);
          if (s.foe && (!s.foe.alive || s.foe.dying)) s.dur = Math.min(s.dur, age + 250);
          if (s.foe) s.foe.pointAt = t;
          var dxp = p1[0] - p0[0], dyp = p1[1] - p0[1], Lp = Math.hypot(dxp, dyp) || 1, nxp = -dyp / Lp, nyp = dxp / Lp;
          if (s.c.scram) { // warp scrambler: a thin line out to the target, then a blue spiral winding round the target end
            line(p0, p1, lw * .7, '150,200,255', .45 * a);
            gb.beginPath();
            for (var q10 = 0; q10 <= 26; q10++) { var up = .68 + .32 * q10 / 26, amp = lw * (1 + 8 * (up - .68) / .32), off = Math.sin(up * 70 - age / 35) * amp, xp = p0[0] + dxp * up + nxp * off, yp = p0[1] + dyp * up + nyp * off; if (q10) gb.lineTo(xp, yp); else gb.moveTo(xp, yp); }
            gb.strokeStyle = 'rgb(100,170,255)'; gb.globalAlpha = .25 * a; gb.lineWidth = lw * 3; gb.stroke(); gb.strokeStyle = 'rgb(170,215,255)'; gb.globalAlpha = .85 * a; gb.lineWidth = lw; gb.stroke();
            blob(p1[0], p1[1], lw * 6, '110,175,255', .5 * a);
          } else { // warp disruptor: two thin teal strands opening into a narrow cone at the target, a pulse running out along them
            for (var k14 = -1; k14 <= 1; k14 += 2) { var e14 = [p1[0] + nxp * k14 * lw * 7, p1[1] + nyp * k14 * lw * 7];
              line(p0, e14, lw * 2.4, '80,225,205', .14 * a); line(p0, e14, lw * .75, '150,255,235', .75 * a);
              var pu = (age / 650 + (k14 + 1) * .25) % 1, pq = lerp(p0, e14, pu); blob(pq[0], pq[1], lw * 3.5, '120,255,230', .8 * a * Math.sin(pu * Math.PI)); }
            blob(p1[0], p1[1], lw * 5, '90,230,210', .4 * a);
          }
        } else if (s.w === 'bomb') { // a stealth bomber's bomb: a slow glowing orb
          var bh2 = lerp(p0, p1, f), pl2 = .7 + .3 * Math.sin(age / 60);
          line(lerp(p0, p1, Math.max(0, f - .05)), bh2, lw * 2, s.c.col, .45); blob(bh2[0], bh2[1], lw * 11 * pl2, s.c.col, .9); blob(bh2[0], bh2[1], lw * 3, '255,255,255', 1);
        } else if (s.w === 'ecm') { // ECM jammer: translucent grey-white bubbles of interference rolling out to the target
          var ea = Math.min(1, f * 5) * Math.min(1, (1 - f) * 4);
          for (var q14 = 0; q14 < 5; q14++) { var ue = ((age / 700) + q14 / 5) % 1; if (ue > f * 1.6) continue; var ce = lerp(p0, p1, ue), re = lw * (2.5 + 8 * ue);
            gb.globalAlpha = .1 * ea; gb.fillStyle = 'rgb(215,222,238)'; gb.beginPath(); gb.ellipse(ce[0], ce[1], re, re * .8, 0, 0, 6.283); gb.fill();
            gb.globalAlpha = .4 * ea; gb.strokeStyle = 'rgb(225,232,245)'; gb.lineWidth = lw * .8; gb.beginPath(); gb.ellipse(ce[0], ce[1], re, re * .8, 0, 3.6, 5.9); gb.stroke(); }
          blob(p1[0], p1[1], lw * 6, '220,230,245', .3 * ea);
        } else if (s.w === 'rail') {
          var head = lerp(p0, p1, f), tail = lerp(p0, p1, Math.max(0, f - .35)), rk = s.c.small ? .6 : 1;
          line(lerp(p0, p1, Math.max(0, f - .9)), head, lw * 1.2 * rk, s.c.col, .22); // ionised wake
          line(tail, head, lw * 2 * rk, s.c.col, .4); line(tail, head, lw * .75 * rk, s.c.core || '255,255,255', 1);
          if (age < 110) blob(p0[0], p0[1], lw * 11 * rk, s.c.col, 1 - age / 110);
        } else if (s.w === 'bolt') {
          var bh = lerp(p0, p1, f), bt = lerp(p0, p1, Math.max(0, f - .12)), bk = s.c.small ? .6 : 1;
          line(bt, bh, lw * 3 * bk, s.c.col, .5); line(bt, bh, lw * 1.1 * bk, s.c.core || '255,255,255', .95); blob(bh[0], bh[1], lw * 6 * bk, s.c.col, .6);
          if (age < 80) blob(p0[0], p0[1], lw * 11 * bk, s.c.col, .8);
        } else if (s.w === 'auto' || s.w === 'shell') {
          var th = lerp(p0, p1, f), tt = lerp(p0, p1, Math.max(0, f - (s.w === 'shell' ? .18 : .1))), ak = s.c.small ? .6 : 1;
          line(tt, th, lw * (s.w === 'shell' ? 2.2 : 1.1) * ak, s.c.col, .8); blob(th[0], th[1], lw * (s.w === 'shell' ? 6 : 3) * ak, '255,230,180', .75);
          if (age < 60) blob(p0[0], p0[1], lw * 10 * ak, '255,220,150', .9);
        } else if (s.w === 'missile') {
          var ff = Math.pow(f, 1.35), mp = curve(s, ff), mprev = curve(s, Math.max(0, ff - .03)), m = SP(mp[0], mp[1]), mb = SP(mprev[0], mprev[1]);
          line(mb, m, lw * (s.c.big ? 3.4 : 2.2), s.c.col, .9); blob(m[0], m[1], lw * (s.c.big ? 13 : s.c.small ? 6 : 9), s.c.col, .9); blob(m[0], m[1], lw * (s.c.big ? 3.5 : 2.5), '255,255,255', 1);
          if (t - s.puff > (lite ? 120 : 45)) { s.puff = t; part({ k: 'smoke', x: mp[0], y: mp[1], vx: 0, vy: 0, age: 0, life: lite ? 700 : 1300, s: s.c.big ? .009 : s.c.small ? .004 : .006, col: s.c.smoke || '180,180,190' }); }
        }
      }
      /* drones and fighters */
      groups.forEach(function (gr) { if (gr.dr) drones(gr, t, dt); });
      /* warp disruption bubbles: a sphere of interference with slowly turning rings */
      groups.forEach(function (gr) {
        if (!gr.bub) return;
        var c = gr.c;
        if (!gr.placed && camZ) { gr.placed = true; if (!onScreen(gr.at)) { var mp = marginPoint(t); if (mp) gr.at = mp; } }
        var ctr = SP(gr.at[0], gr.at[1]), R = c.r * px, pl = .85 + .15 * Math.sin(t / 900);
        blob(ctr[0], ctr[1], R * 1.15, c.col, .16 * pl);
        gb.strokeStyle = 'rgb(' + c.col + ')'; gb.lineWidth = lw * 1.2;
        gb.globalAlpha = .5 * pl; gb.beginPath(); gb.arc(ctr[0], ctr[1], R, 0, 6.283); gb.stroke();
        for (var r = 0; r < 3; r++) { gb.globalAlpha = .3 * pl; gb.beginPath(); gb.ellipse(ctr[0], ctr[1], R, Math.max(1, R * Math.abs(Math.sin(t / 2600 + r * 1.05))), r * 1.05, 0, 6.283); gb.stroke(); }
      });
      /* particles */
      for (i = parts.length - 1; i >= 0; i--) {
        var o = parts[i]; o.age += dt;
        if (o.age >= o.life) { parts.splice(i, 1); continue; }
        if (o.vx !== undefined) { o.x += o.vx * dt; o.y += o.vy * dt; }
        if (o.k === 'smoke' || o.k === 'wreck') continue;
        f = o.age / o.life; var op = SP(o.x, o.y);
        if (o.k === 'spark') { var bk2 = SP(o.x - o.vx * 40, o.y - o.vy * 40); line(bk2, op, lw * 1.2, o.col, 1 - f); }
        else if (o.k === 'flash') blob(op[0], op[1], o.s * px * (1 + f * .6), o.col, (1 - f) * (1 - f));
        else if (o.k === 'ring') { gb.globalAlpha = (o.a || .7) * (1 - f); gb.strokeStyle = 'rgb(' + o.col + ')'; gb.lineWidth = lw * 1.6; gb.beginPath(); gb.arc(op[0], op[1], o.s * px * f, 0, 6.283); gb.stroke(); }
        else if (o.k === 'shield') { // a patch of the shield shell lights up on the side facing the shooter, and fades fast
          var R = o.s * px, e = Math.min(1, f * 6) * (1 - f) * (1 - f);
          for (var q18 = -2; q18 <= 2; q18++) { var a18 = o.a + q18 * .17; blob(op[0] + Math.cos(a18) * R, op[1] + Math.sin(a18) * R * .75, R * (.3 - Math.abs(q18) * .05), o.col, .4 * e); }
          gb.globalAlpha = .3 * e; gb.strokeStyle = 'rgb(' + o.col + ')'; gb.lineWidth = lw; gb.beginPath(); gb.ellipse(op[0], op[1], R, R * .75, 0, o.a - .55, o.a + .55); gb.stroke();
          blob(op[0] + Math.cos(o.a) * R, op[1] + Math.sin(o.a) * R * .75, R * .13, '255,255,255', .7 * e);
        }
        else if (o.k === 'shell') { // under a heavy blow the whole shell glows for a moment
          var Rs = o.s * px * (1 + f * .08), e3 = (1 - f) * Math.min(1, f * 8);
          blob(op[0], op[1], Rs * 1.05, o.col, .14 * e3);
          gb.globalAlpha = .16 * e3; gb.strokeStyle = 'rgb(' + o.col + ')'; gb.lineWidth = lw; gb.beginPath(); gb.ellipse(op[0], op[1], Rs, Rs * .72, 0, 0, 6.283); gb.stroke();
        }
        else if (o.k === 'boost') { // shield booster: wisps of blue-white light streaming round the hull, tinted with the faction's shield
          var ab = Math.sin(f * Math.PI), Rb = o.s * px;
          if (!o.rb) { o.rb = []; for (var k3 = 0; k3 < (lite ? 3 : 6); k3++) o.rb.push([Math.random() * 6.283, .7 + Math.random() * .5, .8 + Math.random() * 1.2, Math.random() < .5 ? 1 : -1]); }
          blob(op[0], op[1], Rb * .9, o.col, .08 * ab);
          for (k3 = 0; k3 < o.rb.length; k3++) {
            var rb = o.rb[k3], a3 = rb[0] + rb[3] * f * 2.4, r3 = Rb * rb[1];
            gb.beginPath();
            for (var q3 = 0; q3 <= 12; q3++) { var u3 = q3 / 12, an3 = a3 + u3 * rb[2] * rb[3], x3 = op[0] + Math.cos(an3) * r3 * (1 + .1 * Math.sin(u3 * 6 + o.age / 90)), y3 = op[1] + Math.sin(an3) * r3 * .42; if (q3) gb.lineTo(x3, y3); else gb.moveTo(x3, y3); }
            gb.strokeStyle = 'rgb(' + o.col + ')'; gb.globalAlpha = .18 * ab; gb.lineWidth = lw * 4; gb.stroke(); gb.strokeStyle = 'rgb(225,240,255)'; gb.globalAlpha = .6 * ab; gb.lineWidth = lw * .9; gb.stroke();
          }
        }
        else if (o.k === 'nanite') { // armour repairer: orange-gold repair patches swirling over the plating, white sparks in them
          var an2 = Math.sin(f * Math.PI);
          for (var q11 = 0; q11 < o.pts.length; q11++) {
            var pt = o.pts[q11], tw = .5 + .5 * Math.sin(o.age / 90 + pt[2] * 3), sx = op[0] + (pt[0] + Math.sin(o.age / 500 + pt[2]) * .003) * px, sy = op[1] + (pt[1] + Math.cos(o.age / 430 + pt[2]) * .002) * px, rr4 = lw * (3 + 3 * tw), st4 = o.age / 150 + pt[2];
            blob(sx, sy, rr4 * 1.4, '255,140,50', .3 * an2 * tw);
            gb.strokeStyle = 'rgb(255,165,70)'; gb.globalAlpha = .75 * an2 * tw; gb.lineWidth = lw; gb.beginPath(); gb.arc(sx, sy, rr4, st4, st4 + 4.2); gb.stroke();
            if (tw > .75) blob(sx, sy, lw * 1.2, '255,255,235', an2);
          }
        }
        else if (o.k === 'burn') { blob(op[0], op[1], o.s * px * (1.8 + f), '255,110,40', .65 * (1 - f)); blob(op[0], op[1], o.s * px * .7, '255,235,190', (1 - f) * (1 - f)); }
        else if (o.k === 'chip') {
          var ra = o.r + o.age * o.vr, cl2 = lw * 2.2; gb.globalAlpha = .8 * (1 - f); gb.strokeStyle = 'rgb(' + o.col + ')'; gb.lineWidth = lw * 1.1;
          gb.beginPath(); gb.moveTo(op[0] - Math.cos(ra) * cl2, op[1] - Math.sin(ra) * cl2); gb.lineTo(op[0] + Math.cos(ra) * cl2, op[1] + Math.sin(ra) * cl2); gb.stroke();
        }
        else if (o.k === 'ember') blob(op[0], op[1], lw * 1.8, o.col, .75 * (1 - f) * (.6 + .4 * Math.sin(o.age / 90 + o.x * 99)));
        else if (o.k === 'cloak') { // EVE: a wave of bright hexagon nodes sweeps along the hull and the ship is gone behind it (rev: decloaking)
          var ec = Math.sin(f * Math.PI), Rc = o.s * px;
          if (!o.pts) { o.pts = []; for (var q16 = 0; q16 < (lite ? 14 : 34); q16++) o.pts.push([(Math.random() - .5) * 1.1, (Math.random() - .5) * .34, Math.random() * 6.283]); }
          var swp = o.rev ? 1 - f : f, cs2 = Math.cos(o.hd || 0), sn2 = Math.sin(o.hd || 0), front = .55 - 1.2 * swp;
          blob(op[0], op[1], Rc * .55, '150,200,255', .08 * ec);
          gb.strokeStyle = 'rgb(200,228,255)'; gb.lineWidth = Math.max(.6, lw * .7);
          for (var q20 = 0; q20 < o.pts.length; q20++) {
            var hx = o.pts[q20], near = o.hd === undefined ? .6 : Math.max(0, 1 - Math.abs(hx[0] - front) * 4), tw2 = .55 + .45 * Math.sin(o.age / 40 + hx[2] * 7); if (near < .05) continue;
            var lx = hx[0] * Rc, ly = hx[1] * Rc, cx2 = op[0] + cs2 * lx - sn2 * ly, cy2 = op[1] + sn2 * lx + cs2 * ly, hr = lw * (1.4 + 1.3 * tw2);
            gb.globalAlpha = .75 * ec * tw2 * near; gb.beginPath(); for (var k4 = 0; k4 < 6; k4++) { var an4 = k4 * 1.047 + .52; if (k4) gb.lineTo(cx2 + Math.cos(an4) * hr, cy2 + Math.sin(an4) * hr); else gb.moveTo(cx2 + Math.cos(an4) * hr, cy2 + Math.sin(an4) * hr); } gb.closePath(); gb.stroke();
            blob(cx2, cy2, hr * 1.2, '190,225,255', .5 * ec * tw2 * near);
          }
        }
        else if (o.k === 'pod') { // a capsule: a small egg with a bright drive; it drifts clear, then warps off (a streak), or is popped
          var pa = o.age, pl = lw * 4.4, pc = Math.cos(o.a), ps = Math.sin(o.a);
          if (o.dies && pa > 1150) { if (!o.popped) { o.popped = 1; boom([o.x, o.y], .008, '255,190,120'); note('Capsule destroyed', '255,135,115'); } continue; }
          if (pa > 1300) {
            o.vx = 0; o.vy = 0; var fw = (pa - 1300) / 600, sw4 = .3 * px * fw * fw;
            line(op, [op[0] + pc * sw4, op[1] + ps * sw4], lw * 2.2, '190,215,255', .5 * (1 - fw)); line(op, [op[0] + pc * sw4, op[1] + ps * sw4], lw * .9, '255,255,255', .85 * (1 - fw));
            if (!o.gone) { o.gone = 1; note('Capsule warped off', '200,215,235'); }
            if (fw > .12) continue;
          }
          gb.globalCompositeOperation = 'source-over'; gb.globalAlpha = .9; gb.fillStyle = 'rgb(46,38,28)'; gb.beginPath(); gb.ellipse(op[0], op[1], pl, pl * .55, o.a, 0, 6.283); gb.fill();
          gb.globalCompositeOperation = 'lighter'; gb.globalAlpha = .75; gb.strokeStyle = 'rgb(255,215,150)'; gb.lineWidth = Math.max(.7, lw * .7); gb.beginPath(); gb.ellipse(op[0], op[1], pl, pl * .55, o.a, 3.6, 5.8); gb.stroke();
          blob(op[0] - pc * pl, op[1] - ps * pl, lw * 4, '255,200,140', .9); blob(op[0] - pc * pl, op[1] - ps * pl, lw * 1.3, '255,255,255', 1);
        }
        else if (o.k === 'harvest') { // a stream of red droplets from the wreck into the Bhaalgorn's hold
          var hv = o.age / 2000;
          for (var q17 = 0; q17 < 14; q17++) { var u17 = hv * 1.4 - q17 * .03; if (u17 < 0 || u17 > 1) continue;
            var hp = SP(o.x + (o.to[0] - o.x) * u17, o.y + (o.to[1] - o.y) * u17 - Math.sin(u17 * Math.PI) * .05);
            blob(hp[0], hp[1], lw * 5, '255,40,40', .8 * (1 - q17 / 14)); blob(hp[0], hp[1], lw * 1.6, '255,200,190', .7 * (1 - q17 / 14)); }
          if (hv > .7) { var mw = SP(o.to[0], o.to[1]); blob(mw[0], mw[1], lw * 30, '255,50,40', Math.min(1, (hv - .7) * 1.5) * (1 - f)); }
        }
        else if (o.k === 'light') blob(op[0], op[1], o.s * px, o.col, .16 * (1 - f) * (1 - f) * Math.min(1, f * 10)); // the blast lighting up the scene round it
        else if (o.k === 'fireball') { // a fireball rolling out in layers, white at the heart to deep red at the edge, breaking up as it fades
          var Rf = o.s * px, rnd2 = rand(o.seed), gf = Math.sqrt(f);
          for (var k15 = 0; k15 < 7; k15++) { var a15 = rnd2() * 6.283, d15 = Rf * (.3 + .9 * gf) * rnd2(), r15 = Rf * (.5 + .9 * gf) * (.6 + .5 * rnd2());
            blob(op[0] + Math.cos(a15) * d15, op[1] + Math.sin(a15) * d15 * .85, r15, o.col[3], .35 * (1 - f)); }
          blob(op[0], op[1], Rf * (.6 + 1.3 * gf), o.col[2], .55 * (1 - f) * (1 - f * .5));
          blob(op[0], op[1], Rf * (.45 + .7 * gf), o.col[1], .7 * Math.max(0, 1 - f * 1.4));
          blob(op[0], op[1], Rf * .45 * (1 - f), o.col[0], Math.max(0, 1 - f * 2));
        }
        else if (o.k === 'streak') { // a lens streak across the view from a big blast
          var ls2 = o.s * px * (.5 + f), es = (1 - f) * (1 - f);
          line([op[0] - ls2, op[1]], [op[0] + ls2, op[1]], lw * 5, o.col, .12 * es); line([op[0] - ls2 * .6, op[1]], [op[0] + ls2 * .6, op[1]], lw * 1.4, '255,250,240', .6 * es);
        }
        else if (o.k === 'debris') { // a burning piece of hull flung out, trailing fire that cools to smoke
          var tl = SP(o.x - o.vx * 220, o.y - o.vy * 220), ed = 1 - f;
          line(tl, op, lw * 2.4, '90,80,75', .25 * ed); line(SP(o.x - o.vx * 110, o.y - o.vy * 110), op, lw * 1.4, o.col, .7 * ed * ed);
          blob(op[0], op[1], lw * 3.2, o.hot, .9 * ed); blob(op[0], op[1], lw * 1.1, '255,250,235', ed);
          o.vx *= .9985; o.vy *= .9985;
        }
        else if (o.k === 'mwd') { // a microwarpdrive lighting: a flash at the stern and a bloom ring round the hull
          var Rm = o.s * px * (.6 + .9 * f), em = (1 - f);
          blob(op[0], op[1], Rm * .9, o.col, .35 * em); blob(op[0], op[1], Rm * .3, '240,248,255', .8 * em * em);
          gb.strokeStyle = 'rgb(' + o.col + ')'; gb.lineWidth = lw * 1.2; gb.globalAlpha = .5 * em; gb.beginPath(); gb.ellipse(op[0], op[1], Rm, Rm * .5, 0, 0, 6.283); gb.stroke();
        }
        else if (o.k === 'wh') {
          var Rw2 = o.s * px, ew = 1 - f, rnd = rand(o.seed);
          if (o.kind === 'scourge') {
            for (var k9 = 0; k9 < 9; k9++) { var a9 = rnd() * 6.283, l9 = Rw2 * (1.2 + 2.4 * rnd()) * Math.min(1, f * 3); line(op, [op[0] + Math.cos(a9) * l9, op[1] + Math.sin(a9) * l9 * .8], lw * (1.7 - f), o.col[1], .55 * ew); }
            blob(op[0], op[1], Rw2 * (1 + f), o.col[2], .25 * ew);
          } else if (o.kind === 'mjolnir') {
            blob(op[0], op[1], Rw2 * (1.4 + f), o.col[1], .45 * ew);
            if (!o.jag || o.age - (o.at || 0) > 70) { o.at = o.age; o.jag = []; for (var b4 = 0; b4 < 3; b4++) { var an4 = Math.random() * 6.283, x4 = 0, y4 = 0, s4 = [[0, 0]]; for (var q4 = 0; q4 < 4; q4++) { an4 += (Math.random() - .5) * 1.4; x4 += Math.cos(an4) * Rw2 * .45; y4 += Math.sin(an4) * Rw2 * .35; s4.push([x4, y4]); } o.jag.push(s4); } }
            gb.strokeStyle = 'rgb(220,235,255)'; gb.lineWidth = lw; gb.globalAlpha = .8 * ew;
            o.jag.forEach(function (s4) { gb.beginPath(); s4.forEach(function (v, i4) { if (i4) gb.lineTo(op[0] + v[0], op[1] + v[1]); else gb.moveTo(op[0] + v[0], op[1] + v[1]); }); gb.stroke(); });
          } else if (o.kind === 'nova') {
            blob(op[0], op[1], Rw2 * (1.5 + f * .8), o.col[1], .5 * ew);
            gb.strokeStyle = 'rgb(' + o.col[1] + ')'; gb.lineWidth = lw * 1.3;
            for (var k10 = 0; k10 < 6; k10++) { var a10 = rnd() * 6.283, cv = (rnd() - .5) * 1.5; gb.beginPath(); for (var q10 = 0; q10 <= 6; q10++) { var u10 = q10 / 6 * Math.min(1, f * 2.5), r10 = Rw2 * (.4 + 2.2 * u10), aa = a10 + cv * u10; if (q10) gb.lineTo(op[0] + Math.cos(aa) * r10, op[1] + Math.sin(aa) * r10 * .8); else gb.moveTo(op[0] + Math.cos(aa) * r10, op[1] + Math.sin(aa) * r10 * .8); } gb.globalAlpha = .5 * ew; gb.stroke(); }
          } else {
            for (var k11 = 0; k11 < 5; k11++) { var a11 = rnd() * 6.283, d11 = Rw2 * .6 * rnd() * (.5 + f); blob(op[0] + Math.cos(a11) * d11, op[1] + Math.sin(a11) * d11, Rw2 * (.9 + f * 1.1), o.col[1], .42 * ew); }
            blob(op[0], op[1], Rw2 * .7 * (1 - f), o.col[0], .8 * ew);
          }
        }
        else if (o.k === 'jump' && !o.warm && FXJ && FXJ.ok) { // a jump as the game shows it (frames of the in-game effect): iris, the blue sphere, the streak; arrivals run backwards
          var wj = o.L * px * 3.2, fj = (o.out ? f : 1 - f) * 27;
          fxFrame(FXJ, fj, false, op[0], op[1], wj, wj * 144 / 128, .5, 80 / 144, 1, o.dir + 1.4); fxFrame(FXJ, fj, false, op[0], op[1], wj, wj * 144 / 128, .5, 80 / 144, .5, o.dir + 1.4);
        }
        else if (o.k === 'jump') {
          var Lj = o.L * px, g2 = o.out ? f : 1 - f, C1 = o.warm ? '255,165,120' : '90,165,255', C2 = o.warm ? '255,235,210' : '175,235,255';
          if (g2 < .4) { // the iris: a grey-white ring round a small glow
            var gi = g2 / .4, ri = Lj * (.5 + 1.1 * gi);
            gb.globalAlpha = .55 * Math.min(1, gi * 3); gb.strokeStyle = 'rgb(205,208,218)'; gb.lineWidth = LW * 1.6; gb.beginPath(); gb.ellipse(op[0], op[1], ri, ri * .55, 0, 0, 6.283); gb.stroke();
            gb.globalAlpha *= .5; gb.beginPath(); gb.ellipse(op[0], op[1], ri * .75, ri * .42, 0, .5, 4); gb.stroke();
            blob(op[0], op[1], Lj * .9 * gi, C1, .75 * gi); blob(op[0], op[1], Lj * .28 * gi, C2, gi);
          } else if (g2 < .78) { // the sphere of light
            var gs = (g2 - .4) / .38, rs = Lj * (1.4 + 1.5 * gs);
            blob(op[0], op[1], rs, C1, .75); blob(op[0], op[1], rs * .45, C2, 1); blob(op[0], op[1], rs * .15, '255,255,255', 1);
            gb.globalAlpha = .3 * (1 - gs); gb.strokeStyle = 'rgb(205,208,218)'; gb.lineWidth = LW; gb.beginPath(); gb.ellipse(op[0], op[1], Lj * 1.6, Lj * .88, 0, 0, 6.283); gb.stroke();
          } else { // the streak: the light stretches out along the jump and is gone
            var gt = (g2 - .78) / .22, ls = Lj * (3 + 15 * gt), ws = Lj * (1.7 - .9 * gt);
            gb.save(); gb.translate(op[0], op[1]); gb.rotate(o.dir);
            gb.globalAlpha = .8 * (1 - gt); gb.drawImage(spr(C1), -ws * .6, -ws, ls + ws, ws * 2);
            gb.globalAlpha = .9 * (1 - gt); gb.drawImage(spr(C2), 0, -ws * .35, ls * .7, ws * .7); gb.restore();
          }
        }
        else if (o.k === 'survey') { // survey scanner: a thin blue sphere swelling out from the ship
          var Rv = o.s * px * Math.pow(f, .7), ev = (1 - f) * Math.min(1, f * 8);
          blob(op[0], op[1], Rv, '110,180,255', .1 * ev);
          gb.strokeStyle = 'rgb(150,210,255)'; gb.lineWidth = lw * 1.7; gb.globalAlpha = .8 * ev; gb.beginPath(); gb.ellipse(op[0], op[1], Rv, Rv * .8, 0, 0, 6.283); gb.stroke();
          gb.globalAlpha = .25 * ev; gb.beginPath(); gb.ellipse(op[0], op[1], Rv * .92, Rv * .7, 0, 3.4, 6); gb.stroke();
        }
        else if (o.k === 'chunk') { blob(op[0], op[1], lw * 4, o.col, .9 * (1 - f * .5)); blob(op[0], op[1], lw * 1.5, '255,250,230', 1 - f); }
        else if (o.k === 'prism') { var hh2 = (o.h0 + o.age * .4) % 360, rgb = 'hsl(' + hh2 + ',100%,70%)'; gb.globalAlpha = Math.sin(f * Math.PI) * .9; gb.fillStyle = rgb; gb.beginPath(); gb.arc(op[0], op[1], lw * 1.6, 0, 6.283); gb.fill(); }
        else if (o.k === 'crawl') {
          if (o.age - o.at > 55) { // fresh crackle: three short jagged branches out from the hit
            o.at = o.age; o.jag = [];
            for (var b2 = 0; b2 < 3; b2++) { var an3 = Math.random() * 6.283, x0 = 0, y0 = 0, sg2 = [[0, 0]]; for (var q12 = 0; q12 < 4; q12++) { an3 += (Math.random() - .5) * 1.6; x0 += Math.cos(an3) * o.s / 4; y0 += Math.sin(an3) * o.s / 4 * .7; sg2.push([x0, y0]); } o.jag.push(sg2); }
          }
          for (var b3 = 0; b3 < o.jag.length; b3++) {
            var jg2 = o.jag[b3]; gb.beginPath(); for (var q13 = 0; q13 < jg2.length; q13++) { var jx = op[0] + jg2[q13][0] * px, jy = op[1] + jg2[q13][1] * px; if (q13) gb.lineTo(jx, jy); else gb.moveTo(jx, jy); }
            gb.globalAlpha = .45 * (1 - f); gb.strokeStyle = 'rgb(' + o.col + ')'; gb.lineWidth = lw * 3; gb.stroke();
            gb.globalAlpha = 1 - f; gb.strokeStyle = 'rgb(255,255,255)'; gb.lineWidth = lw * .8; gb.stroke();
          }
        }
      }
      drawLog(t);
      gb.globalAlpha = 1; gb.globalCompositeOperation = 'source-over';
    }

    /* small helpers, all in picture fractions */
    function P(x, y) { return [x * fx.width, y * fx.height]; }
    function S(f) { return f * Math.max(fx.width, fx.height); }
    function glow(x, y, r, rgb, a) {
      if (a <= 0.003) return;
      var p = P(x, y), R = S(r), gr = g.createRadialGradient(p[0], p[1], 0, p[0], p[1], R);
      gr.addColorStop(0, 'rgba(' + rgb + ',' + a.toFixed(3) + ')');
      gr.addColorStop(.35, 'rgba(' + rgb + ',' + (a * .28).toFixed(3) + ')');
      gr.addColorStop(1, 'rgba(' + rgb + ',0)');
      g.fillStyle = gr; g.fillRect(p[0] - R, p[1] - R, R * 2, R * 2);
    }
    function streak(x, y, len, thick, rgb, a, ang) {
      var p = P(x, y); g.save(); g.translate(p[0], p[1]); g.rotate(ang || 0); g.scale(1, thick);
      var L = S(len), gr = g.createRadialGradient(0, 0, 0, 0, 0, L);
      gr.addColorStop(0, 'rgba(' + rgb + ',' + a.toFixed(3) + ')'); gr.addColorStop(.25, 'rgba(' + rgb + ',' + (a * .25).toFixed(3) + ')'); gr.addColorStop(1, 'rgba(' + rgb + ',0)');
      g.fillStyle = gr; g.beginPath(); g.arc(0, 0, L, 0, 6.2832); g.fill(); g.restore();
    }
    function wave(t, p, a, b) { return .5 + .5 * (Math.sin(t / a + p) * .6 + Math.sin(t / b + p * 1.7) * .4); }
    function rand(seed) { return function () { seed = (seed * 16807) % 2147483647; return (seed - 1) / 2147483646; }; }
    var cache = {};

    /* --- shared layers --- */
    function engines(t) {
      for (var i = 0; i < A.engines.length; i++) {
        var e = A.engines[i], f = wave(t, i * 2.1, 170, 410) * .5 + .5;
        glow(e[0], e[1], .028 * e[2], A.engine, .55 * e[2] * f);
        glow(e[0], e[1], .006 * e[2], '255,255,255', .7 * e[2] * f);
      }
    }
    function sun(t) {
      if (!A.sun) return;
      var s = A.sun, b = .85 + .15 * Math.sin(t / 2300);
      glow(s[0], s[1], .16 * s[3], s[2], .32 * b);
      glow(s[0], s[1], .03 * s[3], '255,255,255', .8 * b);
      streak(s[0], s[1], .5 * s[3], .012, s[2], .55 * b, 0);
      streak(s[0], s[1], .12 * s[3], .05, s[2], .25 * b, Math.PI / 2);
      /* lens ghosts along the line through the middle of the screen */
      var cx = .5, cy = .5;
      for (var i = 1; i <= 3; i++) {
        var f = .45 * i, gx = s[0] + (cx - s[0]) * f * 2, gy = s[1] + (cy - s[1]) * f * 2;
        glow(gx, gy, .02 + i * .012, s[2], .05 * b);
      }
      (A.glow || []).forEach(function (q, i) { glow(q[0], q[1], .3, q[2], q[3] * (.7 + .3 * Math.sin(t / 5000 + i))); });
    }
    var warp = { next: 6000 + Math.random() * 8000, t0: -1e9, x: 0, y: 0 };
    function warpIn(t) {
      if (t > warp.next) {
        warp.t0 = t; warp.next = t + 16000 + Math.random() * 18000;
        warp.x = Math.random() < .5 ? .06 + Math.random() * .18 : .76 + Math.random() * .18; warp.y = .15 + Math.random() * .7;
      }
      var p = (t - warp.t0) / 900;
      if (p < 0 || p > 1) return;
      var a = p < .15 ? p / .15 : 1 - (p - .15) / .85;
      streak(warp.x - .04 * (1 - p), warp.y, .22 * (1 - p * .5), .02, A.engine, .9 * a, 0);
      glow(warp.x, warp.y, .05, '255,255,255', .6 * a);
    }

    /* --- one effect per faction --- */
    var FX = {
      amarr: function (t) {
        /* the sun's rays fan out, breathe and slowly turn: two counter-rotating fans */
        var s = A.sun, p = P(s[0], s[1]), L = Math.hypot(fx.width, fx.height) * 1.1;
        if (!cache.rays) {
          var q = rand(21), cv = document.createElement('canvas'), n, R = 512;
          cv.width = cv.height = R * 2; n = cv.getContext('2d'); n.translate(R, R); n.globalCompositeOperation = 'lighter';
          for (var i = 0; i < 30; i++) {
            var a = i / 30 * 6.2832 + q() * .18, wd = .01 + q() * .035, gr = n.createRadialGradient(0, 0, 0, 0, 0, R);
            gr.addColorStop(0, 'rgba(255,220,160,' + (.14 + q() * .16).toFixed(3) + ')'); gr.addColorStop(.5, 'rgba(255,205,130,.05)'); gr.addColorStop(1, 'rgba(255,205,130,0)');
            n.fillStyle = gr; n.beginPath(); n.moveTo(0, 0); n.lineTo(Math.cos(a - wd) * R, Math.sin(a - wd) * R); n.lineTo(Math.cos(a + wd) * R, Math.sin(a + wd) * R); n.closePath(); n.fill();
          }
          cache.rays = cv;
        }
        var spread = 1 + .08 * Math.sin(t / 5200);
        g.save(); g.translate(p[0], p[1]); g.rotate(t / 95000 * 6.2832); g.scale(spread, spread);
        g.globalAlpha = .55 + .2 * Math.sin(t / 3100); g.drawImage(cache.rays, -L, -L, L * 2, L * 2); g.restore();
        g.save(); g.translate(p[0], p[1]); g.rotate(-t / 150000 * 6.2832 + 1.1); g.scale(2 - spread, 2 - spread);
        g.globalAlpha = .35 + .15 * Math.sin(t / 4300 + 2); g.drawImage(cache.rays, -L, -L, L * 2, L * 2); g.restore();
        g.globalAlpha = 1;
        /* gold dust drifting through the light */
        if (!cache.dust) cache.dust = motes(41, 46);
        drawMotes(t, cache.dust, '255,214,150', -.004, .002);
        (A.sparks || []).forEach(function (q, i) { glow(q[0], q[1], .012, '255,225,170', .5 * wave(t, i * 3, 300, 900)); });
      },
      caldari: function (t) {
        /* active scan: a ring leaves the star every 7 s and lights the hex grid as it passes */
        var s = A.sun, p = P(s[0], s[1]), period = 7000, ph = (t % period) / period, R = Math.hypot(fx.width, fx.height) * 1.1 * ph, band = S(.05);
        if (!cache.hex) cache.hex = hexes(fx.width, fx.height, S(.022));
        g.save(); g.beginPath(); g.arc(p[0], p[1], R + band, 0, 6.2832); g.arc(p[0], p[1], Math.max(0, R - band), 0, 6.2832, true); g.clip();
        g.globalAlpha = (1 - ph) * .7; g.drawImage(cache.hex, 0, 0); g.restore(); g.globalAlpha = 1;
        g.strokeStyle = 'rgba(190,225,255,' + ((1 - ph) * .45).toFixed(3) + ')'; g.lineWidth = Math.max(.75, 1.5 * k);
        g.beginPath(); g.arc(p[0], p[1], R, 0, 6.2832); g.stroke();
        /* pulses of light running down the exhaust trails, away from the ships */
        var d = A.trail, aspect = fx.width / fx.height;
        A.engines.forEach(function (e, i) {
          var per = 2600 + i * 370, u = ((t + i * 911) % per) / per, dist = .05 + u * .55;
          var x = e[0] + d[0] * dist, y = e[1] + d[1] * dist * aspect;
          streak(x, y, .06 * e[2], .05, A.engine, .55 * (1 - u) * e[2], Math.atan2(d[1], d[0]));
        });
      },
      gallente: function (t) {
        /* aurora veils drift across, the station's lights twinkle, motes rise */
        for (var i = 0; i < 3; i++) {
          var cx = ((t / 70000 + i / 3) % 1.4) - .2, cy = .25 + .25 * i + Math.sin(t / 9000 + i * 2) * .05;
          var p = P(cx, cy); g.save(); g.translate(p[0], p[1]); g.rotate(-.25 + Math.sin(t / 12000 + i) * .1); g.scale(1, .16);
          var R = S(.45), gr = g.createRadialGradient(0, 0, 0, 0, 0, R), col = i === 1 ? '90,150,255' : '70,235,190';
          gr.addColorStop(0, 'rgba(' + col + ',.16)'); gr.addColorStop(.5, 'rgba(' + col + ',.05)'); gr.addColorStop(1, 'rgba(' + col + ',0)');
          g.fillStyle = gr; g.beginPath(); g.arc(0, 0, R, 0, 6.2832); g.fill(); g.restore();
        }
        if (!cache.lights) { var q = rand(77), r = A.lights; cache.lights = []; for (var j = 0; j < 40; j++) cache.lights.push([r[0] + q() * (r[2] - r[0]), r[1] + q() * (r[3] - r[1]), q() * 6.28, q() > .7 ? '255,226,170' : '160,255,230']); }
        cache.lights.forEach(function (l) { var a = Math.max(0, Math.sin(t / 900 + l[2] * 3)); glow(l[0], l[1], .006, l[3], .9 * a * a * a); });
        if (!cache.dust) cache.dust = motes(33, 30);
        drawMotes(t, cache.dust, '120,240,200', 0, -.01);
      },
      minmatar: function (t) {
        /* embers drifting up through the battle (the guns themselves are on the battle layer) */
        if (!cache.dust) cache.dust = motes(57, 50);
        drawMotes(t, cache.dust, '255,150,70', .002, -.016, true);
        glow(A.sun[0], A.sun[1], .25, '255,180,120', .12 + .08 * Math.sin(t / 700) * Math.sin(t / 1900));
      },
      guristas: function (t) {
        /* a pirate base on alert: two searchlights sweep, warning beacons blink, wrecks burn, a cyno now and then */
        var b = P(A.beacon[0], A.beacon[1]), L = Math.hypot(fx.width, fx.height);
        for (var i = 0; i < 2; i++) {
          var a = (i ? .15 : .85) * Math.PI + Math.sin(t / 5200 + i * 2.4) * .55, wd = .06;
          var gr = g.createRadialGradient(b[0], b[1], 0, b[0], b[1], L);
          gr.addColorStop(0, 'rgba(255,224,120,.22)'); gr.addColorStop(1, 'rgba(255,224,120,0)');
          g.fillStyle = gr; g.beginPath(); g.moveTo(b[0], b[1]);
          g.lineTo(b[0] + Math.cos(a - wd) * L, b[1] + Math.sin(a - wd) * L); g.lineTo(b[0] + Math.cos(a + wd) * L, b[1] + Math.sin(a + wd) * L); g.closePath(); g.fill();
        }
        if (!cache.bea) { var q = rand(66); cache.bea = []; for (var j = 0; j < 7; j++) cache.bea.push([.05 + q() * .9, .2 + q() * .7, q() * 2400, q() > .4 ? '255,200,60' : '255,70,50']); }
        cache.bea.forEach(function (x) { if ((t + x[2]) % 2400 < 700) glow(x[0], x[1], .012, x[3], .95); });
        A.fires.forEach(function (f, i) { glow(f[0], f[1], .03, '255,150,60', .35 + .3 * wave(t, i * 4, 90, 230)); });
        if (!cache.cyno) cache.cyno = { next: t + 9000, t0: -1e9 };
        var c = cache.cyno; if (t > c.next) { c.t0 = t; c.x = .1 + Math.random() * .8; c.y = .2 + Math.random() * .6; c.next = t + 14000 + Math.random() * 12000; }
        var u = (t - c.t0) / 1600;
        if (u >= 0 && u < 1) {
          glow(c.x, c.y, .04 + u * .14, '255,236,170', (1 - u) * .9);
          var cp = P(c.x, c.y); g.strokeStyle = 'rgba(255,230,150,' + ((1 - u) * .6).toFixed(2) + ')'; g.lineWidth = Math.max(.75, 1.5 * k);
          g.beginPath(); g.arc(cp[0], cp[1], S(.05 + u * .17), 0, 6.2832); g.stroke();
        }
      },
      angel: function (t) {
        /* heat haze: warm bands of light shimmering sideways across the picture */
        for (var i = 0; i < 4; i++) {
          var cy = .18 + i * .2 + Math.sin(t / 7000 + i * 1.7) * .03, cx = .5 + Math.sin(t / 11000 + i) * .15, p = P(cx, cy);
          g.save(); g.translate(p[0], p[1]); g.scale(1, .08 + .03 * Math.sin(t / 900 + i * 2));
          var R = S(.6), gr = g.createRadialGradient(0, 0, 0, 0, 0, R);
          gr.addColorStop(0, 'rgba(255,170,90,.10)'); gr.addColorStop(1, 'rgba(255,170,90,0)');
          g.fillStyle = gr; g.beginPath(); g.arc(0, 0, R, 0, 6.2832); g.fill(); g.restore();
        }
        /* flak: bursts popping over the station, each a flash and a ring that fades */
        if (!cache.flak) cache.flak = [];
        if (!cache.flakNext || t > cache.flakNext) { var f = A.flak; cache.flak.push({ t0: t, x: f[0] + Math.random() * (f[2] - f[0]), y: f[1] + Math.random() * (f[3] - f[1]) }); cache.flakNext = t + 250 + Math.random() * 900; }
        cache.flak = cache.flak.filter(function (b) {
          var u = (t - b.t0) / 1400; if (u > 1 || u < 0) return u < 0;
          glow(b.x, b.y, .012 + u * .02, '255,214,150', (1 - u) * (u < .1 ? 1 : .5));
          var bp = P(b.x, b.y); g.strokeStyle = 'rgba(255,190,120,' + ((1 - u) * .45).toFixed(3) + ')'; g.lineWidth = Math.max(.6, k);
          g.beginPath(); g.arc(bp[0], bp[1], S(.008 + u * .03), 0, 6.2832); g.stroke();
          return true;
        });
        /* nav lights on the prongs */
        A.navs.forEach(function (n, i) { if ((t + i * 600) % 1800 < 220) glow(n[0], n[1], .01, '255,60,40', .95); });
        /* the Khizriel's microwarpdrive cycles every 9 s: its exhausts flare and a bloom ring kicks out behind it */
        var mw = (t % 9000) / 9000;
        if (mw < .12) A.mwd.forEach(function (n) {
          var e = A.engines[n], f = Math.sin(mw / .12 * Math.PI), ep = P(e[0], e[1]);
          glow(e[0], e[1], .05, '255,214,150', .55 * f); streak(e[0] + .03, e[1], .09, .12, '255,200,130', .5 * f, 0);
          g.strokeStyle = 'rgba(255,214,160,' + (.5 * (1 - mw / .12)).toFixed(3) + ')'; g.lineWidth = Math.max(.6, k);
          g.beginPath(); g.arc(ep[0], ep[1], S(.01 + mw * .35), 0, 6.2832); g.stroke();
        });
        if (!cache.dust) cache.dust = motes(13, 40);
        drawMotes(t, cache.dust, '255,190,120', -.006, -.002);
      },
      bloodraiders: function (t) {
        /* blood mist: dark red clouds that swell and drift; the sun beats like a heart */
        if (!cache.mist) { var q = rand(88); cache.mist = []; for (var i = 0; i < 7; i++) cache.mist.push([q(), .15 + q() * .75, .18 + q() * .22, q() * 6.28]); }
        cache.mist.forEach(function (m) {
          var x = ((m[0] + t / 160000) % 1.3) - .15, y = m[1] + Math.sin(t / 9000 + m[3]) * .03;
          glow(x, y, m[2] * (1 + .1 * Math.sin(t / 3000 + m[3])), '150,10,20', .16);
        });
        var beat = t % 1600, b = beat < 140 ? beat / 140 : beat < 300 ? 1 - (beat - 140) / 160 : beat < 420 ? (beat - 300) / 120 * .6 : beat < 600 ? .6 * (1 - (beat - 420) / 180) : 0;
        glow(A.sun[0], A.sun[1], .22, '255,60,50', .12 + .18 * b);
        /* the harvest (a stream of blood from each kill into the Bhaalgorn's hold) is drawn by the battle layer */
        if (!cache.dust) cache.dust = motes(31, 45);
        drawMotes(t, cache.dust, '255,70,60', .003, .006, true);
      },
      sansha: function (t) {
        /* Incursion: every six seconds a pulse rolls out of the mothership, and signal rings ripple from it */
        var c = A.core, u = (t % 6000) / 6000, p = P(c[0], c[1]);
        glow(c[0], c[1], .1 + u * .5, '120,255,140', .18 * (1 - u) * (1 - u));
        g.lineWidth = Math.max(.6, 1.2 * k);
        for (var i = 0; i < 3; i++) {
          var v = ((t / 3200) + i / 3) % 1, R = S(.04 + v * .3);
          g.strokeStyle = 'rgba(150,255,170,' + (.35 * (1 - v)).toFixed(3) + ')';
          g.beginPath(); g.ellipse(p[0], p[1], R, R * .55, -.12, 0, 6.2832); g.stroke();
        }
        A.lamps.forEach(function (l, i) { glow(l[0], l[1], .012, i === 2 ? '220,255,240' : '255,170,90', .6 * wave(t, i * 2, 400, 1100)); });
        /* every frigate crewed by True Slaves: their implants glow green in step with the pulse */
        A.engines.forEach(function (e, i) { glow(e[0] + .012, e[1] - .006, .008, '140,255,150', .25 + .55 * (1 - u) * (1 - u)); });
      },
      serpentis: function (t) {
        /* toxic gas: long lime and violet wisps curling slowly through the scene */
        for (var i = 0; i < 5; i++) {
          var cx = ((t / 90000 + i / 5) % 1.4) - .2, cy = .2 + .15 * i + Math.sin(t / 8000 + i * 1.3) * .06, p = P(cx, cy);
          g.save(); g.translate(p[0], p[1]); g.rotate(Math.sin(t / 10000 + i) * .5); g.scale(1, .22);
          var R = S(.22), gr = g.createRadialGradient(0, 0, 0, 0, 0, R), col = i % 2 ? '170,110,255' : '170,255,80';
          gr.addColorStop(0, 'rgba(' + col + ',.14)'); gr.addColorStop(.6, 'rgba(' + col + ',.04)'); gr.addColorStop(1, 'rgba(' + col + ',0)');
          g.fillStyle = gr; g.beginPath(); g.arc(0, 0, R, 0, 6.2832); g.fill(); g.restore();
        }
        /* the carrier's and the Vindicator's green running lights, chasing down the hull */
        A.greens.forEach(function (l, i) { var ph = ((t / 1600) - i * .12) % 1; glow(l[0], l[1], .007, '170,255,110', ph < .25 ? .9 * (1 - ph / .25) : .1); });
        if (!cache.dust) cache.dust = motes(71, 40);
        drawMotes(t, cache.dust, '190,255,120', .004, -.004);
      },
      jove: function (t) {
        /* bioluminescence: slow pulses of light travel along the big hull, its lights breathe, spores drift */
        var h = A.hull;
        for (var j = 0; j < 2; j++) {
          var u = ((t / 5200) + j * .5) % 1, pos = u * (h.length - 1), i = Math.floor(pos), f = pos - i, a = h[i], b = h[Math.min(h.length - 1, i + 1)];
          var x = a[0] + (b[0] - a[0]) * f, y = a[1] + (b[1] - a[1]) * f, s = Math.sin(u * Math.PI);
          glow(x, y, .05, '150,255,170', .35 * s); glow(x, y, .012, '230,255,220', .6 * s);
        }
        h.forEach(function (p, i) { glow(p[0], p[1], .02, '170,255,160', .15 * wave(t, i * 1.3, 900, 2300)); });
        glow(A.sun[0], A.sun[1], .3, '220,230,150', .1 + .05 * Math.sin(t / 4000));
        if (!cache.dust) cache.dust = motes(19, 55);
        drawMotes(t, cache.dust, '200,255,170', .002, -.005, true);
      },
      drifters: function (t) {
        /* the hive's heart: a white flash now and then, wormhole ripples rolling outwards, the old beam shimmering */
        var s = A.sun, u = (t % 11000) / 11000, p = P(s[0], s[1]);
        if (u < .08) glow(s[0], s[1], .2 + u * 3, '230,255,250', .7 * (1 - u / .08));
        for (var i = 0; i < 4; i++) {
          var v = ((t / 4800) + i / 4) % 1;
          g.strokeStyle = 'rgba(190,255,240,' + (.28 * (1 - v) * Math.min(1, v * 5)).toFixed(3) + ')'; g.lineWidth = Math.max(.6, (2 - v) * k);
          g.beginPath(); g.arc(p[0], p[1], S(.05 + v * .45), 0, 6.2832); g.stroke();
        }
        streak(.25, .42, .35, .03, '200,255,240', .25 + .1 * Math.sin(t / 300) * Math.sin(t / 1700), 0);
        /* the hive pulls the debris back in: specks spiral towards the heart and wink out */
        if (!cache.pull) { var q = rand(29); cache.pull = []; for (var j = 0; j < 30; j++) cache.pull.push([q() * 6.28, .12 + q() * .3, q() * 6000]); }
        cache.pull.forEach(function (d) {
          var v = ((t + d[2]) % 6000) / 6000, r = d[1] * (1 - v), an = d[0] + v * 2.2;
          glow(s[0] + Math.cos(an) * r, s[1] + Math.sin(an) * r * 1.7, .004, '210,255,245', .8 * Math.min(1, v * 4) * (1 - v));
        });
        if (!cache.dust) cache.dust = motes(5, 50);
        drawMotes(t, cache.dust, '200,255,245', -.01, 0, true);
      },
      mordus: function (t) {
        /* deck lights (the target locks on the Guristas are drawn by the battle layer) */
        A.deck.forEach(function (d, i) { glow(d[0], d[1], .008, '255,190,110', .7 * wave(t, i * 2.3, 500, 1300)); });
      },
      triglavian: function (t) {
        /* the Abyss: red cloud drifting through; the Trinary glyph (three linked points) shimmers by the Leshak */
        for (var i = 0; i < 4; i++) {
          var cx = ((t / 120000 + i / 4) % 1.4) - .2, cy = .15 + .22 * i + Math.sin(t / 9000 + i) * .04;
          glow(cx, cy, .22, '200,40,25', .1 + .04 * Math.sin(t / 2500 + i));
        }
        var L = A.leshak, p = P(L[0], L[1]), R = S(.06), a = t / 9000, sh = .45 + .35 * Math.sin(t / 700) * Math.sin(t / 1900);
        g.lineWidth = Math.max(.6, 1.1 * k); g.strokeStyle = 'rgba(255,120,80,' + (.55 * sh).toFixed(3) + ')';
        var pts = [0, 1, 2].map(function (j) { var an = a + j * 2.0944 - Math.PI / 2; return [p[0] + Math.cos(an) * R, p[1] + Math.sin(an) * R]; });
        g.beginPath(); g.moveTo(pts[0][0], pts[0][1]); g.lineTo(pts[1][0], pts[1][1]); g.lineTo(pts[2][0], pts[2][1]); g.closePath(); g.stroke();
        g.beginPath(); g.arc(p[0], p[1], R * 1.25, 0, 6.2832); g.stroke();
        pts.forEach(function (q, j) { var fx2 = q[0] / fx.width, fy2 = q[1] / fx.height; glow(fx2, fy2, .012, '255,160,110', (.6 + .4 * Math.sin(t / 400 + j * 2)) * sh); });
        A.hot.forEach(function (h, j) { glow(h[0], h[1], .02, '255,90,50', .5 * wave(t, j * 2.4, 300, 800)); });
      },
      edencom: function (t) {
        /* a storm: the sky flickers as lightning runs through it, and static crawls over the vorton coils */
        if (!cache.storm || t > cache.storm.next) cache.storm = { t0: t, next: t + 2500 + Math.random() * 4500, x: .1 + Math.random() * .8, y: .1 + Math.random() * .6 };
        var u = (t - cache.storm.t0) / 500;
        if (u < 1) { var fl = (u < .15 ? 1 : u < .3 ? .3 : u < .45 ? .9 : 1 - u); glow(cache.storm.x, cache.storm.y, .35, '170,210,255', .22 * fl); }
        g.lineWidth = Math.max(.6, 1.1 * k);
        A.coils.forEach(function (c, j) {
          glow(c[0], c[1], .03, '140,200,255', .4 + .3 * Math.sin(t / 90 + j));
          if (Math.random() < .5) {
            var p = P(c[0], c[1]), an = Math.random() * 6.2832, len = S(.02 + Math.random() * .04);
            g.strokeStyle = 'rgba(200,230,255,' + (.5 + Math.random() * .4).toFixed(2) + ')'; g.beginPath(); g.moveTo(p[0], p[1]);
            for (var s = 1; s <= 4; s++) g.lineTo(p[0] + Math.cos(an) * len * s / 4 + (Math.random() - .5) * len * .4, p[1] + Math.sin(an) * len * s / 4 + (Math.random() - .5) * len * .4);
            g.stroke();
          }
        });
        if (!cache.dust) cache.dust = motes(61, 40);
        drawMotes(t, cache.dust, '190,220,255', -.003, .002, true);
      },
      ore: function (t) {
        /* the Pioneer's mining foreman burst every 8 s: an ochre ring rolls out over the field */
        var fb = (t % 8000) / 8000, fp = P(A.foreman[0], A.foreman[1]);
        if (fb < .35) { var v = fb / .35; g.strokeStyle = 'rgba(255,200,110,' + (.45 * (1 - v)).toFixed(3) + ')'; g.lineWidth = Math.max(.75, 2 * k * (1 - v)); g.beginPath(); g.arc(fp[0], fp[1], S(.02 + v * .5), 0, 6.2832); g.stroke(); glow(A.foreman[0], A.foreman[1], .05, '255,200,120', .4 * (1 - v)); }
        /* rock dust drifting through the field, and ore glinting on the asteroid faces */
        if (!cache.dust) cache.dust = motes(23, 60);
        drawMotes(t, cache.dust, '200,190,160', .004, .001);
        if (!cache.glints) { var q = rand(17); cache.glints = []; A.rocks.forEach(function (r) { for (var j = 0; j < 6; j++) { var a = q() * 6.28, d = Math.sqrt(q()) * r[2]; cache.glints.push([r[0] + Math.cos(a) * d, r[1] + Math.sin(a) * d * (fx.width / fx.height), q() * 6000, q() > .5 ? '255,214,140' : '170,255,220']); } }); }
        cache.glints.forEach(function (gl) {
          var u = ((t + gl[2]) % 6000) / 6000; if (u > .08) return;
          var a = Math.sin(u / .08 * Math.PI); glow(gl[0], gl[1], .008, gl[3], .9 * a);
          streak(gl[0], gl[1], .02, .08, gl[3], .7 * a, 0); streak(gl[0], gl[1], .014, .08, gl[3], .5 * a, Math.PI / 2);
        });
      },
      sisters: function (t) {
        /* the Odysseus' rings give off a slow halo */
        var h = A.halo, p = P(h[0], h[1]), L = S(.5);
        g.save(); g.translate(p[0], p[1]); g.rotate(t / 60000 * 6.2832);
        for (var i = 0; i < 6; i++) {
          var an = i / 6 * 6.2832, gr = g.createRadialGradient(0, 0, 0, 0, 0, L);
          gr.addColorStop(0, 'rgba(255,225,225,' + (.07 + .04 * Math.sin(t / 3000 + i)).toFixed(3) + ')'); gr.addColorStop(1, 'rgba(255,225,225,0)');
          g.fillStyle = gr; g.beginPath(); g.moveTo(0, 0); g.lineTo(Math.cos(an - .07) * L, Math.sin(an - .07) * L); g.lineTo(Math.cos(an + .07) * L, Math.sin(an + .07) * L); g.closePath(); g.fill();
        }
        g.restore();
        glow(h[0], h[1], .08, '150,200,255', .25 + .1 * Math.sin(t / 1200));
        /* expedition command burst (probing and hacking boost) every 10 s, crimson and white */
        var eb = (t % 10000) / 10000;
        if (eb < .3) { var v = eb / .3; g.lineWidth = Math.max(.75, 2 * k * (1 - v)); g.strokeStyle = 'rgba(255,140,140,' + (.5 * (1 - v)).toFixed(3) + ')'; g.beginPath(); g.arc(p[0], p[1], S(.03 + v * .45), 0, 6.2832); g.stroke(); g.strokeStyle = 'rgba(255,255,255,' + (.35 * (1 - v)).toFixed(3) + ')'; g.beginPath(); g.arc(p[0], p[1], S(.02 + v * .4), 0, 6.2832); g.stroke(); }
        /* it can warp cloaked: every 14 s a cloak shimmer sweeps over the hull, nose to rings */
        var cs = (t % 14000) / 14000, hb = A.hullbox;
        if (cs < .2) {
          var cx2 = hb[0] + (hb[2] - hb[0]) * (cs / .2), c0 = P(cx2, hb[1]), c1 = P(cx2, hb[3]), gw = S(.04);
          var grd = g.createLinearGradient(c0[0] - gw, 0, c0[0] + gw, 0);
          grd.addColorStop(0, 'rgba(200,230,255,0)'); grd.addColorStop(.5, 'rgba(220,240,255,.22)'); grd.addColorStop(1, 'rgba(200,230,255,0)');
          g.fillStyle = grd; g.fillRect(c0[0] - gw, c0[1], gw * 2, c1[1] - c0[1]);
        }
        /* (the probes themselves are flown by the battle layer: launch, formation, scans, result, recall) */
      },
      concord: function (t) {
        /* covert hulls: no police lights. Dim navigation lights blinking slowly on the Pacifiers, and now and then a
           cloak shimmer passing over one of the far pair (they are covert ops ships) */
        A.strobes.forEach(function (s, i) {
          var ph = (t + i * 410) % 2600, on = ph < 120;
          glow(s[0], s[1], .008, i % 2 ? '200,220,255' : '255,120,110', on ? .8 : .12);
        });
        var cyc = (t % 9000) / 9000, w = [[.6, .23], [.773, .263]][Math.floor(t / 9000) % 2];
        if (cyc < .25) { var f = cyc / .25; glow(w[0] - .03 + f * .06, w[1], .03, '170,210,255', .25 * Math.sin(f * Math.PI)); }
      },
      photon: function (t) {
        if (!cache.stars) { var q = rand(9); cache.stars = []; for (var i = 0; i < 90; i++) cache.stars.push([q(), q(), q() * 6.28, .3 + q() * .7]); }
        cache.stars.forEach(function (s) { var a = Math.max(0, Math.sin(t / 1400 + s[2] * 5)); glow(s[0], s[1], .004 * s[3] + .002, '200,230,255', .9 * a * a); });
        glow(.5 + .25 * Math.sin(t / 30000), .45, .45, '60,120,170', .08);
      }
    };
    function motes(seed, n) { var q = rand(seed), m = []; for (var i = 0; i < n; i++) m.push([q(), q(), .3 + q() * .7, q() * 6.28]); return m; }
    function drawMotes(t, m, rgb, vx, vy, flick) {
      var sec = t / 1000;
      for (var i = 0; i < m.length; i++) {
        var o = m[i], x = ((o[0] + vx * sec * o[2] + Math.sin(sec * .3 + o[3]) * .01) % 1 + 1) % 1, y = ((o[1] + vy * sec * o[2]) % 1 + 1) % 1;
        var a = (flick ? .5 + .5 * Math.sin(sec * 6 + o[3] * 9) : .7) * o[2] * Math.min(1, Math.min(y, 1 - y) * 6);
        var p = P(x, y), r = Math.max(.7, (1 + o[2] * 1.6) * k);
        g.fillStyle = 'rgba(' + rgb + ',' + a.toFixed(2) + ')'; g.beginPath(); g.arc(p[0], p[1], r, 0, 6.2832); g.fill();
      }
    }
    function hexes(w, h, s) {
      var cv = document.createElement('canvas'), n, hw = s * Math.sqrt(3), row, x, y, i;
      cv.width = w; cv.height = h; n = cv.getContext('2d'); n.strokeStyle = 'rgba(170,215,255,.55)'; n.lineWidth = Math.max(.6, k);
      for (row = 0; row * s * 1.5 < h + s * 2; row++) {
        y = row * s * 1.5;
        for (x = (row % 2) * hw / 2; x < w + hw; x += hw) {
          n.beginPath();
          for (i = 0; i < 6; i++) { var an = Math.PI / 6 + i * Math.PI / 3; n[i ? 'lineTo' : 'moveTo'](x + s * Math.cos(an), y + s * Math.sin(an)); }
          n.closePath(); n.stroke();
        }
      }
      return cv;
    }

    /* --- the loop: camera drift + parallax, light layer at ~30 fps, paused when hidden --- */
    function frame(now, force) {
      var t = reduce ? 20000 : now - t0, tp = t * PACE;
      camera(t);
      nearDust(t);
      if (!reduce && now - lastB >= (lite ? 50 : 25)) { var bd = Math.min(100, lastB ? now - lastB : 16) * PACE; bt += bd; battle(bt, bd); lastB = now; }
      if (!force && now - last < (lite ? 125 : 41)) return; last = now;
      g.setTransform(1, 0, 0, 1, 0, 0); g.globalAlpha = 1; g.globalCompositeOperation = 'source-over';
      g.clearRect(0, 0, fx.width, fx.height);
      g.globalCompositeOperation = 'lighter';
      sun(tp);
      if (FX[A.fx]) FX[A.fx](tp);
      engines(tp);
      if (!reduce) warpIn(tp);
      g.globalCompositeOperation = 'source-over';
    }
    function loop(now) {
      if (!running || !mine()) return;
      /* watch the first few seconds: if frames take longer than ~25 ms (under ~40 fps), go lite for good:
         no dust layer, light effects at 8 fps. The art still pans with the page. */
      if (!lite && prev && now - t0 > 1500) {
        gaps.push(now - prev);
        if (gaps.length >= 90) { gaps.sort(function (a, b) { return a - b; }); if (gaps[45] > 25) { lite = true; near.style.display = 'none'; } gaps = []; }
      }
      prev = now;
      frame(now, false);
      requestAnimationFrame(loop);
    }
    function start() { if (running || reduce || document.hidden) return; running = true; prev = 0; gaps = []; lastB = 0; shots = []; requestAnimationFrame(loop); }
    function stop() { running = false; }

    /* patch: [x0, y0, x1, y1, dx, dy, feather, texture, brightness] hides words printed on event art.
       Best way (patchPixels): CCP's image service allows cross-site reads (CORS), so a copy of the picture is
       read pixel by pixel and the box is filled smoothly from the colours all round its edge (a harmonic fill,
       like a soap film stretched over the hole), then the fine detail (stars) of the patch of sky at (dx, dy) is
       laid on top. Fallback (patchBands, if the copy can't be read): strips from just outside the box, shrunk to a
       few pixels and stretched back over it. Either way the picture stays on CCP's server. */
    function patchBands(q) {
      (function () {
        var c = CR || [0, 0, 1, 1], nw = img.naturalWidth, nh = img.naturalHeight;
        function X(f) { return (c[0] + f * (c[2] - c[0])) * nw; }
        function Y(f) { return (c[1] + f * (c[3] - c[1])) * nh; }
        var x = X(q[0]), y = Y(q[1]), w = X(q[2]) - x, h = Y(q[3]) - y, strip = Math.max(2, nh * .012);
        var cv = document.createElement('canvas'), n = cv.getContext('2d'), W2 = cv.width = Math.max(1, Math.round(w)), H2 = cv.height = Math.max(1, Math.round(h));
        /* a strip just outside one side of the box, shrunk to 24 pixels so only its colours are left */
        function band(sx, sy, sw, sh, col) { var b = document.createElement('canvas'), m = b.getContext('2d'); b.width = col ? 1 : 24; b.height = col ? 24 : 1; m.drawImage(img, sx, sy, sw, sh, 0, 0, b.width, b.height); return b; }
        /* lay a strip over the whole box, solid at its own side and gone by 'reach' of the way across */
        function lay(b, side, reach) {
          var t2 = document.createElement('canvas'), m = t2.getContext('2d'), v = side === 't' || side === 'b', gr;
          t2.width = W2; t2.height = H2; m.drawImage(b, 0, 0, W2, H2);
          gr = v ? m.createLinearGradient(0, 0, 0, H2) : m.createLinearGradient(0, 0, W2, 0);
          var near = side === 't' || side === 'l';
          gr.addColorStop(near ? 0 : 1, '#000'); gr.addColorStop(near ? reach : 1 - reach, 'rgba(0,0,0,0)'); gr.addColorStop(near ? 1 : 0, 'rgba(0,0,0,0)');
          m.globalCompositeOperation = 'destination-in'; m.fillStyle = gr; m.fillRect(0, 0, W2, H2);
          n.drawImage(t2, 0, 0);
        }
        var sw2 = Math.max(2, nw * .008);
        n.imageSmoothingEnabled = true;
        n.drawImage(band(x, y + h, w, strip), 0, 0, W2, H2);           // bottom colours everywhere
        lay(band(x, y - strip, w, strip), 't', .45);                    // top colours fading down
        lay(band(x - sw2, y, sw2, h, true), 'l', .2);                   // left and right edges, so the sides blend too
        lay(band(x + w, y, sw2, h, true), 'r', .2);
        var sm = document.createElement('canvas'), smn = sm.getContext('2d');           // soften: down to a few pixels and back up
        sm.width = Math.max(2, Math.round(W2 / 14)); sm.height = Math.max(2, Math.round(H2 / 14));
        smn.drawImage(cv, 0, 0, sm.width, sm.height); n.clearRect(0, 0, W2, H2); n.drawImage(sm, 0, 0, W2, H2);
        if (q[8]) { n.fillStyle = 'rgba(0,0,0,' + (1 - q[8]) + ')'; n.fillRect(0, 0, W2, H2); }      // darken, where the edges above are lit
        n.globalAlpha = q[7] || .35;                                                                     // texture (stars) from further on
        n.drawImage(img, X(q[0] + q[4]), Y(q[1] + q[5]), w, h, 0, 0, W2, H2);
        n.globalAlpha = 1; n.globalCompositeOperation = 'source-over';
        var ff = q[6] || .12, fe = Math.min(.25, Math.min(w, h) * ff / W2), fv = Math.min(.25, Math.min(w, h) * ff / H2);
        n.globalCompositeOperation = 'destination-in';
        [[W2, 0, fe], [0, H2, fv]].forEach(function (d) {
          var gr = n.createLinearGradient(0, 0, d[0], d[1]);
          gr.addColorStop(0, 'rgba(0,0,0,0)'); gr.addColorStop(d[2], '#000'); gr.addColorStop(1 - d[2], '#000'); gr.addColorStop(1, 'rgba(0,0,0,0)');
          n.fillStyle = gr; n.fillRect(0, 0, W2, H2);
        });
        cv.className = 'sc-patch';
        cv.style.cssText = 'position:absolute;left:' + q[0] * 100 + '%;top:' + q[1] * 100 + '%;width:' + (q[2] - q[0]) * 100 + '%;height:' + (q[3] - q[1]) * 100 + '%';
        cam.insertBefore(cv, fx);
      })();
    }

    function patchPixels(q, src) {
      var c = CR || [0, 0, 1, 1], nw = src.naturalWidth, nh = src.naturalHeight;
      function X(f) { return (c[0] + f * (c[2] - c[0])) * nw; }
      function Y(f) { return (c[1] + f * (c[3] - c[1])) * nh; }
      var x = Math.round(X(q[0])), y = Math.round(Y(q[1])), w = Math.max(4, Math.round(X(q[2])) - x), h = Math.max(4, Math.round(Y(q[3])) - y);
      var W2 = w + 2, H2 = h + 2;
      function read(sx, sy, sw, sh, dw, dh) { var t = document.createElement('canvas'), m = t.getContext('2d'); t.width = dw; t.height = dh; m.drawImage(src, sx, sy, sw, sh, 0, 0, dw, dh); return m.getImageData(0, 0, dw, dh).data; }
      var d = read(x - 1, y - 1, W2, H2, W2, H2);                       // the box and a one-pixel frame round it (throws if not readable)
      var sx = Math.round(X(q[0] + q[4])), sy = Math.round(Y(q[1] + q[5]));
      var S = read(sx, sy, w, h, w, h);                                 // texture source, full size
      var B = (function () {                                            // and the same, blurred (down to 1/8 and back up)
        var t = document.createElement('canvas'), m = t.getContext('2d'), u = document.createElement('canvas'), n2 = u.getContext('2d');
        t.width = Math.max(2, Math.round(w / 8)); t.height = Math.max(2, Math.round(h / 8)); m.drawImage(src, sx, sy, w, h, 0, 0, t.width, t.height);
        u.width = w; u.height = h; n2.imageSmoothingEnabled = true; n2.drawImage(t, 0, 0, w, h); return n2.getImageData(0, 0, w, h).data;
      })();
      var s2 = Math.max(1, Math.ceil(Math.max(w / 110, h / 36))), cw = Math.ceil(w / s2), ch = Math.ceil(h / s2), GW = cw + 2, GH = ch + 2;
      var out = new Uint8ClampedArray(w * h * 4), tex = q[7] || .8, bright = q[8] || 1;
      for (var k = 0; k < 3; k++) {
        var g9 = new Float32Array(GW * GH), sum = 0, cnt = 0, i, j, a0, a1, v, n;
        var P9 = function (ix, iy) { return d[(iy * W2 + ix) * 4 + k]; };
        for (i = 0; i < cw; i++) {                                       // frame of the coarse grid = the box's frame, averaged
          a0 = 1 + i * s2; a1 = Math.min(w, a0 + s2 - 1);
          var tp = 0, bt = 0; for (v = a0; v <= a1; v++) { tp += P9(v, 0); bt += P9(v, H2 - 1); }
          g9[i + 1] = tp / (a1 - a0 + 1); g9[(GH - 1) * GW + i + 1] = bt / (a1 - a0 + 1); sum += g9[i + 1] + g9[(GH - 1) * GW + i + 1]; cnt += 2;
        }
        for (j = 0; j < ch; j++) {
          a0 = 1 + j * s2; a1 = Math.min(h, a0 + s2 - 1);
          var lf = 0, rt = 0; for (v = a0; v <= a1; v++) { lf += P9(0, v); rt += P9(W2 - 1, v); }
          g9[(j + 1) * GW] = lf / (a1 - a0 + 1); g9[(j + 1) * GW + GW - 1] = rt / (a1 - a0 + 1); sum += g9[(j + 1) * GW] + g9[(j + 1) * GW + GW - 1]; cnt += 2;
        }
        g9[0] = P9(0, 0); g9[GW - 1] = P9(W2 - 1, 0); g9[(GH - 1) * GW] = P9(0, H2 - 1); g9[GH * GW - 1] = P9(W2 - 1, H2 - 1);
        for (j = 1; j <= ch; j++) for (i = 1; i <= cw; i++) g9[j * GW + i] = sum / cnt;
        for (n = 0; n < 900; n++) for (j = 1; j <= ch; j++) for (i = 1; i <= cw; i++) {   // relax (over-relaxed Gauss-Seidel)
          var id = j * GW + i; g9[id] += 1.85 * ((g9[id - 1] + g9[id + 1] + g9[id - GW] + g9[id + GW]) / 4 - g9[id]);
        }
        for (j = 0; j < h; j++) {                                        // back up to full size (bilinear), then add the texture
          var gy = Math.min(GH - 1.001, Math.max(0, (j + .5) / s2 + .5)), y0 = Math.floor(gy), fy = gy - y0;
          for (i = 0; i < w; i++) {
            var gx = Math.min(GW - 1.001, Math.max(0, (i + .5) / s2 + .5)), x0 = Math.floor(gx), fx2 = gx - x0, o = y0 * GW + x0;
            var base = (g9[o] * (1 - fx2) + g9[o + 1] * fx2) * (1 - fy) + (g9[o + GW] * (1 - fx2) + g9[o + GW + 1] * fx2) * fy;
            var p = (j * w + i) * 4;
            out[p + k] = base * bright + (S[p + k] - B[p + k]) * tex;
          }
        }
      }
      for (var m9 = 3; m9 < out.length; m9 += 4) out[m9] = 255;
      var cv = document.createElement('canvas'), cx = cv.getContext('2d'), fe = Math.max(3, Math.round(Math.min(w, h) * (q[6] || .06)));
      cv.width = w; cv.height = h; cx.putImageData(new ImageData(out, w, h), 0, 0);
      cx.globalCompositeOperation = 'destination-in';                   // soft edge, a few pixels wide
      [[w, 0, fe / w], [0, h, fe / h]].forEach(function (dd) {
        var gr = cx.createLinearGradient(0, 0, dd[0], dd[1]), e = Math.min(.3, dd[2]);
        gr.addColorStop(0, 'rgba(0,0,0,0)'); gr.addColorStop(e, '#000'); gr.addColorStop(1 - e, '#000'); gr.addColorStop(1, 'rgba(0,0,0,0)');
        cx.fillStyle = gr; cx.fillRect(0, 0, w, h);
      });
      cv.className = 'sc-patch';
      cv.style.cssText = 'position:absolute;left:' + q[0] * 100 + '%;top:' + q[1] * 100 + '%;width:' + (q[2] - q[0]) * 100 + '%;height:' + (q[3] - q[1]) * 100 + '%';
      cam.insertBefore(cv, fx);
    }
    /* run the patches, then show the picture: words must never flash up while the copy loads (3.5 s at most) */
    function patchArt(done) {
      var P = A.patch || [], fin = false;
      function finish(ok, src) {
        if (fin) return; fin = true;
        P.forEach(function (q) { try { if (ok) patchPixels(q, src); else patchBands(q); } catch (e) { try { patchBands(q); } catch (e2) { } } });
        done();
      }
      if (!P.length) return done();
      if (!/ctfassets\.net/.test(A.src)) return finish(false);
      var copy = new Image(); copy.crossOrigin = 'anonymous';
      copy.onload = function () { finish(true, copy); };
      copy.onerror = function () { finish(false); };
      setTimeout(function () { finish(false); }, 3500);
      copy.src = A.src + '?fm=jpg&q=92&w=1920';
    }
    img.onload = function () { patchArt(function () { root.classList.add('ready'); }); };
    img.onerror = function () { root.classList.add('noart'); };
    img.src = pickSrc();
    layout();
    var rs; window.addEventListener('resize', function () { if (!mine()) return; clearTimeout(rs); rs = setTimeout(layout, 150); });
    window.addEventListener('pointermove', function (e) { mx = e.clientX / W * 2 - 1; my = e.clientY / H * 2 - 1; }, { passive: true });
    document.addEventListener('visibilitychange', function () { if (!mine()) return; document.hidden ? stop() : start(); });
    start();
  }
  scene();
  window.essScene = scene; // rebuilds the background, e.g. after the page theme changes
})();
