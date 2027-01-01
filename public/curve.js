// curve.js - 紀錄查詢網頁的「噴灑過程」曲線圖
// 有曲線的紀錄才顯示按鈕；沒有曲線或讀取失敗時，頁面和原本相同。使用 record.html 的 BASE、esc。
(() => {
  let owner = {}, index = {}; // 紀錄 → 授權、紀錄 → 有曲線的局
  const cache = new Map();
  const $ = (tag, attrs = {}, ...kids) => {
    const svg = ['svg', 'path', 'line', 'rect', 'text', 'circle'].includes(tag);
    const el = svg ? document.createElementNS('http://www.w3.org/2000/svg', tag) : document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
    el.append(...kids);
    return el;
  };
  const get = async q => {
    const r = await fetch(`${BASE}/api/load_vr_curve.php?${new URLSearchParams(q)}`);
    const j = await r.json();
    return j.success ? j.data : null;
  };

  // 一般查詢只有一個授權；一門課程可能有好幾台頭盔，就傳入多個
  window.curveLoadIndex = async users => {
    owner = {}; index = {}; cache.clear();
    await Promise.all([users].flat().map(async user => {
      try {
        const rounds = (await get({ user }))?.rounds ?? {};
        for (const id in rounds) { owner[id] = user; index[id] = rounds[id]; }
      } catch { /* 沒有曲線功能 */ }
    }));
  };
  window.curveButton = r => index[r.record_id]?.includes(r.round)
    ? `<button class="curve-btn" data-rec="${esc(r.record_id)}" data-round="${r.round}">曲線圖</button>` : '';

  const CHARTS = [
    { key: 'distance',  name: '與火源距離',   unit: 'm',    dp: 2, zero: true },
    { key: 'remain',    name: '藥劑剩餘量',   unit: '%',    dp: 0, min: 0, max: 100 },
    { key: 'frequency', name: '左右掃射頻率', unit: '次/秒', dp: 1, zero: true, ref: 1.2, smooth: true },
    { key: 'arm',       name: '抬手角度',     unit: '°',    dp: 0, zero: true, ref: 80 },
    { key: 'aim',       name: '瞄準高度',     unit: 'm',    dp: 2, band: [-0.3, 0.3], clamp: 3, ok: 'aim_ok' },
  ];
  const W = 640, H = 150, L = 46, R = 12, T = 10, B = 22;
  const REMARK = { 0: '瞄準良好', 1: '瞄準偏高', 2: '瞄準偏低', 3: '瞄準不穩定' };

  // 和頭盔結算頁相同：頻率以前後 0.5 秒平均顯示
  function values(c, d) {
    const raw = c[d.key].map((v, i) => d.ok && !c[d.ok][i] ? null : d.clamp ? Math.max(-d.clamp, Math.min(d.clamp, v)) : v);
    if (!d.smooth) return raw;
    return raw.map((_, i) => {
      let s = 0, n = 0;
      c.t.forEach((t, j) => { if (Math.abs(t - c.t[i]) <= 0.5) { s += raw[j]; n++; } });
      return s / n;
    });
  }
  function ticks(lo, hi) {
    const raw = (hi - lo) / 4, p = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 2.5, 5, 10].map(m => m * p).find(s => s >= raw);
    const out = [];
    for (let v = Math.ceil(lo / step - 1e-9) * step; v <= hi + step * 1e-6; v += step) out.push(+v.toFixed(6));
    return out;
  }

  function chart(c, d, hover) {
    const ys = values(c, d), seen = ys.filter(v => v !== null);
    const all = [...seen, ...(d.ref ? [d.ref] : []), ...(d.band ?? []), ...(d.zero ? [0] : [])];
    let lo = d.min ?? Math.min(...all), hi = d.max ?? Math.max(...all);
    if (d.max === undefined) hi += (hi - lo || 1) * 0.08;
    if (d.min === undefined && !d.zero) lo -= (hi - lo || 1) * 0.08;
    const tMax = Math.max(c.t[c.t.length - 1], 1);
    const x = t => L + t / tMax * (W - L - R), y = v => T + (hi - v) / (hi - lo) * (H - T - B);
    const svg = $('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': `${d.name}（${d.unit}）` });
    if (d.band) svg.append($('rect', { x: L, width: W - L - R, y: y(d.band[1]), height: y(d.band[0]) - y(d.band[1]), class: 'cv-band' }));
    for (const v of ticks(lo, hi)) svg.append(
      $('line', { x1: L, x2: W - R, y1: y(v), y2: y(v), class: 'cv-grid' }),
      $('text', { x: L - 6, y: y(v) + 4, 'text-anchor': 'end' }, String(v)));
    for (const t of ticks(0, tMax)) svg.append($('text', { x: x(t), y: H - 6, 'text-anchor': 'middle' }, `${t}s`));
    if (d.ref) svg.append($('line', { x1: L, x2: W - R, y1: y(d.ref), y2: y(d.ref), class: 'cv-ref' }));
    let path = '', pen = false;
    ys.forEach((v, i) => {
      if (v === null) { pen = false; return; }
      if (c.gap[i]) pen = false;
      const next = ys[i + 1];
      const alone = !pen && (next === undefined || next === null || c.gap[i + 1]);
      path += `${pen ? 'L' : 'M'}${x(c.t[i]).toFixed(1)} ${y(v).toFixed(1)}${alone ? 'h.01' : ''}`;
      pen = true;
    });
    svg.append($('path', { d: path, class: 'cv-line' }));
    const cross = $('line', { y1: T, y2: H - B, class: 'cv-cross' }), dot = $('circle', { r: 4, class: 'cv-dot' });
    svg.append(cross, dot);
    const now = $('span', { class: 'cv-now' });
    hover.views.push(i => {
      const on = i !== null;
      cross.style.display = on ? '' : 'none';
      dot.style.display = on && ys[i] !== null ? '' : 'none';
      now.textContent = on ? `${c.t[i].toFixed(1)} 秒：${ys[i] === null ? '未對準火源' : `${ys[i].toFixed(d.dp)} ${d.unit}`}` : '';
      if (!on) return;
      cross.setAttribute('x1', x(c.t[i])); cross.setAttribute('x2', x(c.t[i]));
      if (ys[i] !== null) { dot.setAttribute('cx', x(c.t[i])); dot.setAttribute('cy', y(ys[i])); }
    });
    svg.addEventListener('pointermove', e => {
      const b = svg.getBoundingClientRect(), t = ((e.clientX - b.left) / b.width * W - L) / (W - L - R) * tMax;
      let best = 0;
      c.t.forEach((v, i) => { if (Math.abs(v - t) < Math.abs(c.t[best] - t)) best = i; });
      hover.set(best);
    });
    svg.addEventListener('pointerleave', () => hover.set(null));
    const note = d.ref ? `虛線：參考值 ${d.ref}` : d.band ? `色帶：±${d.band[1]} m` : '';
    return $('section', { class: 'cv-chart' },
      $('div', { class: 'cv-head' }, $('b', {}, `${d.name}（${d.unit}）`), $('span', { class: 'cv-note' }, note), now), svg);
  }

  function table(c) {
    const t = $('table', {}), cols = [['時間 (秒)', 't'], ...CHARTS.map(d => [`${d.name} (${d.unit})`, d.key])];
    t.append($('tr', {}, ...cols.map(h => $('th', {}, h[0]))));
    c.t.forEach((_, i) => t.append($('tr', {}, ...cols.map(([, k]) => $('td', {}, k === 'aim' && !c.aim_ok[i] ? '—' : String(c[k][i]))))));
    return $('details', { class: 'cv-table' }, $('summary', {}, '原始數值'), $('div', {}, t));
  }

  function show(c, title) {
    const tile = (name, v, unit, dp = 1) => $('div', { class: 'cv-tile' }, $('span', {}, name), $('b', {}, v === null ? '—' : `${v.toFixed(dp)} ${unit}`));
    const hover = { views: [], set(i) { this.views.forEach(f => f(i)); } };
    const close = $('button', { class: 'btn-back', type: 'button' }, '關閉');
    const box = $('dialog', { class: 'cv-dialog', 'aria-label': '噴灑過程' },
      $('div', { class: 'cv-title' }, $('h2', {}, '噴灑過程'), $('span', {}, title), close),
      $('div', { class: 'cv-tiles' },
        tile('噴灑時間', c.spray_time, '秒'), tile('藥劑用量', c.used_percent, '%', 0), tile('平均距離', c.mean_distance, 'm', 2),
        tile('平均掃射頻率', c.mean_frequency, '次/秒'), tile('平均掃射幅度', c.mean_amplitude, '°', 0), tile('平均抬手角度', c.mean_arm, '°', 0),
        tile('平均瞄準高度', c.mean_aim, 'm', 2), tile('瞄準火源底部', c.base_percent, '%', 0)),
      ...(REMARK[c.remark] ? [$('p', { class: 'cv-remark' }, REMARK[c.remark])] : []),
      $('p', { class: 'cv-note' }, '橫軸是第一次噴灑後經過的秒數，線條中斷代表停止噴灑。'),
      ...CHARTS.map(d => chart(c, d, hover)), table(c));
    hover.set(null);
    close.onclick = () => box.close();
    box.addEventListener('click', e => { if (e.target === box) box.close(); });
    box.addEventListener('close', () => box.remove());
    document.body.append(box);
    box.showModal();
  }

  document.addEventListener('click', async e => {
    const b = e.target.closest?.('.curve-btn');
    if (!b) return;
    b.disabled = true;
    try {
      const id = b.dataset.rec;
      if (!cache.has(id)) {
        const d = await get({ user: owner[id], record: id });
        if (!d) throw new Error();
        cache.set(id, d.curves);
      }
      const cells = b.closest('tr').children;
      show(cache.get(id)[b.dataset.round], [1, 3, 5, 6].map(i => cells[i].textContent.trim()).join('　'));
    } catch { b.textContent = '讀取失敗，再試一次'; }
    finally { b.disabled = false; }
  });

  document.head.append($('style', {}, `
    .curve-btn{background:transparent;border:1px solid var(--accent);color:var(--accent);border-radius:5px;padding:.2rem .6rem;font:inherit;cursor:pointer}
    .curve-btn:hover{background:rgba(0,212,255,.1)}
    .cv-dialog{margin:auto;width:min(760px,94vw);max-height:92vh;overflow:auto;background:var(--panel);color:var(--text);border:1px solid var(--border);border-radius:12px;padding:1.25rem}
    .cv-dialog::backdrop{background:rgba(0,0,0,.65)}
    .cv-title{display:flex;align-items:center;gap:1rem;margin-bottom:1rem}.cv-title h2{font-size:1.1rem;white-space:nowrap}
    .cv-title span{color:var(--muted);font-size:.8rem;flex:1}
    .cv-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:.5rem}
    .cv-tile{background:var(--surface);border-radius:8px;padding:.5rem .7rem}.cv-tile span{display:block;color:#94a3b8;font-size:.72rem}
    .cv-remark{margin-top:.75rem;font-weight:600}
    .cv-note{color:#94a3b8;font-size:.75rem}p.cv-note{margin:.75rem 0}
    .cv-chart{margin-top:.75rem}.cv-head{display:flex;gap:.75rem;align-items:baseline;font-size:.85rem}
    .cv-now{margin-left:auto;font-variant-numeric:tabular-nums}
    .cv-chart svg{display:block;width:100%;touch-action:pan-y}.cv-chart text{fill:#94a3b8;font-size:11px}
    .cv-grid{stroke:var(--border)}.cv-ref{stroke:#94a3b8;stroke-dasharray:5 4}.cv-band{fill:rgba(148,163,184,.14)}
    .cv-line{fill:none;stroke:#00a8cc;stroke-width:2;stroke-linejoin:round;stroke-linecap:round}
    .cv-cross{stroke:#94a3b8}.cv-dot{fill:#00a8cc;stroke:var(--panel);stroke-width:2}
    @media(max-width:600px){.cv-chart text{font-size:16px}.cv-line{stroke-width:3}.cv-title{flex-wrap:wrap}.cv-title span{order:3;flex-basis:100%}.cv-title h2{flex:1}}
    .cv-table{margin-top:1rem;font-size:.8rem}.cv-table summary{cursor:pointer}.cv-table div{max-height:260px;overflow:auto;margin-top:.5rem}
    .cv-table table{min-width:0}`));
})();
