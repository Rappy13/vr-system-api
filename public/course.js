// course.js - 紀錄查詢網頁的「課程」功能（建立課程、匯入名單、現場登記 QR code、頭盔）
// 伺服器沒有開放時什麼都不做，頁面和原本完全一樣。使用 record.html 的 BASE、esc、showPage、account、resultFrom。
(() => {
  const API = `${BASE}/api/course.php`;
  const KEY = 'fireaway.course';          // 分頁關閉就清掉
  const RECENT = 'fireaway.courses';      // 只記課程代碼和名稱，不記密碼
  let session = null, course = null, timer = 0;
  let picking = '', byCode = false;       // 清單上正在輸入密碼的課程；是否改用代碼開啟
  const taipeiToday = () => new Date(Date.now() + 8 * 3600e3).toISOString().slice(0, 10);
  const $ = id => document.getElementById(id);

  fetch(API).then(r => r.json()).then(j => {
    const mode = j?.data?.mode;
    const preview = new URLSearchParams(location.search).get('courses') === '1';
    if (mode === 'on' || (mode === 'preview' && preview)) start();
  }).catch(() => {});

  // ── 給查詢結果用：代碼 → 姓名（只有開啟課程的人看得到）──
  window.courseLookup = code => course?.entries.find(e => e.code === code) || null;

  async function call(action, data = {}) {
    let json;
    const started = session;
    try {
      const res = await fetch(API, {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action, session, ...data }),
      });
      json = await res.json();
      if (res.status === 401 && action !== 'login') close();
    } catch (e) { throw new Error('無法連線至伺服器'); }
    if (started && session !== started) throw new Error(''); // 等待時已經離開這門課程
    if (!json.success) throw new Error(json.message);
    if (json.data?.session) {
      session = json.data.session;
      sessionStorage.setItem(KEY, session);
    }
    if (json.data?.course) { course = json.data.course; remember(); render(); }
    return json;
  }

  const recent = () => { try { return JSON.parse(localStorage.getItem(RECENT)) || []; } catch { return []; } };
  function remember() {
    const c = account?.courses.find(c => c.code === course.code); // 清單上的名稱、日期、密碼狀態跟著更新
    if (c) Object.assign(c, { name: course.name, end_date: course.end_date, locked: course.locked, ended: course.end_date < taipeiToday() });
    const list = recent().filter(c => c.code !== course.code);
    list.unshift({ code: course.code, name: course.name });
    localStorage.setItem(RECENT, JSON.stringify(list.slice(0, 8)));
  }
  function forget(code) {
    localStorage.setItem(RECENT, JSON.stringify(recent().filter(c => c.code !== code)));
  }

  function start() {
    const css = document.createElement('style');
    css.textContent = `
      #page-course { flex-direction: column; }
      .cs-main { width: 100%; max-width: 1080px; margin: 0 auto; padding: 1.5rem; display: grid; gap: 1.25rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .cs-card { background: var(--panel); border: 1px solid var(--border); border-radius: 12px; padding: 1.25rem; min-width: 0; }
      .cs-wide { grid-column: 1 / -1; }
      .cs-card h2 { font-size: 1rem; font-weight: 600; margin-bottom: 1rem; }
      .cs-sub { font-size: .9rem; font-weight: 600; margin: 1.5rem 0 .6rem; }
      .cs-card p { color: #94a3b8; font-size: .85rem; line-height: 1.7; margin-bottom: .75rem; }
      .cs-card .field-group { margin-bottom: 1rem; }
      .cs-card .field-label { color: #94a3b8; }
      .cs-row { display: flex; gap: .6rem; flex-wrap: wrap; align-items: center; }
      .cs-row > .field-input { flex: 1 1 9rem; width: auto; min-width: 0; }
      .cs-btn { background: var(--surface); border: 1px solid var(--border); color: var(--text); padding: .6rem 1rem; border-radius: 6px; cursor: pointer; font: inherit; font-size: .85rem; white-space: nowrap; }
      .cs-btn:hover { border-color: var(--accent); }
      .cs-btn:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
      .cs-btn.primary { background: var(--accent); border-color: var(--accent); color: #001018; font-weight: 700; }
      .cs-btn.danger { color: #fca5a5; }
      .cs-btn:disabled { opacity: .5; cursor: not-allowed; }
      .cs-mine { display: grid; gap: .5rem; margin-bottom: 1.25rem; max-height: 15rem; overflow-y: auto; }
      .cs-mine .cs-btn { display: flex; justify-content: space-between; gap: 1rem; text-align: left; white-space: normal; }
      .cs-mine .cs-btn[aria-pressed=true] { border-color: var(--accent); background: rgba(0,212,255,.1); }
      .cs-list { max-height: none; }
      .cs-list .cs-btn { padding: .9rem 1rem; font-size: .95rem; }
      .cs-list b { font-weight: 600; overflow-wrap: anywhere; }
      .cs-mine span { color: #94a3b8; white-space: nowrap; }
      .cs-scroll { overflow-x: auto; }
      .cs-card table { min-width: 0; font-size: .88rem; }
      .cs-card td, .cs-card th { text-align: left; padding: .6rem .5rem; }
      .cs-card td.act { text-align: right; }
      .cs-card td.act .cs-btn { padding: .35rem .65rem; margin-left: .3rem; }
      .cs-card td.cs-dev { white-space: normal; padding: .8rem 0; }
      .cs-dev .cs-row + .cs-row, .cs-dev p + .cs-row { margin-top: .6rem; }
      .cs-dev .cs-btn { padding: .35rem .65rem; }
      .cs-un { padding: .9rem 0; border-top: 1px solid var(--border); }
      .cs-un > div { display: flex; flex-wrap: wrap; gap: .2rem .9rem; margin-bottom: .6rem; font-size: .88rem; }
      .cs-un span { color: #94a3b8; }
      .cs-qr { background: #fff; border-radius: 8px; padding: 12px; width: 200px; height: 200px; flex: none; }
      .cs-qr svg { width: 100%; height: 100%; display: block; }
      .cs-code { font-family: 'Rajdhani', sans-serif; font-weight: 700; letter-spacing: 1px; color: var(--accent); }
      .cs-msg { min-height: 1.4rem; font-size: .88rem; padding: 0 1.5rem; max-width: 1080px; width: 100%; margin: 1rem auto 0; color: var(--success); }
      .cs-msg:not(:empty) { position: sticky; top: .75rem; z-index: 5; width: calc(100% - 3rem); max-width: calc(1080px - 3rem); padding: .6rem 1rem; background: var(--surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: 0 6px 20px rgba(0,0,0,.5); }
      .cs-msg.err { color: #fca5a5; }
      textarea.field-input { min-height: 7rem; resize: vertical; }
      #page-course [hidden] { display: none !important; }
      @media (max-width: 760px) { .cs-main { grid-template-columns: minmax(0, 1fr); padding: 1rem; } }
      @media print { body * { visibility: hidden; } #cs-print, #cs-print * { visibility: visible; color: #000 !important; } #cs-print { position: fixed; inset: 0; text-align: center; border: 0; background: #fff; } .cs-qr { width: 60vmin; height: 60vmin; margin: 2rem auto; } #cs-print .cs-row { display: block; } #cs-print button, #cs-print .noprint { display: none; } }`;
    document.head.appendChild(css);

    // 內部試用時，使用說明也要帶著參數才會顯示課程的章節
    document.querySelectorAll('a[href="record_manual.html"]').forEach(a => { a.href += location.search; });

    const s = document.createElement('script');
    s.src = 'res/qrcode.js';
    s.onload = () => course && render();
    document.head.appendChild(s);

    const btn = document.createElement('button');
    btn.className = 'menu-item';
    btn.id = 'btn-course';
    btn.innerHTML = '<b>課程與名單</b><span>建立課程、匯入學員、現場掃碼登記</span>';
    const open = () => { showPage('course'); say(''); render(); };
    btn.onclick = open;
    $('btn-download').before(btn);
    // 教官不一定知道 Email，用課程代碼就能開啟
    const direct = document.createElement('button');
    direct.className = 'btn-text';
    direct.id = 'btn-course-direct';
    direct.textContent = '我是教官，用課程代碼開啟課程';
    direct.onclick = open;
    $('entry-more').append(direct);
    document.addEventListener('account', () => { // 換帳號時一併關閉課程，避免下一個人看到姓名
      if (!account && session) { call('logout').catch(() => {}); close(); }
      picking = ''; byCode = false;
      renderAccount();
      render();
    });

    const page = document.createElement('div');
    page.id = 'page-course';
    page.className = 'page';
    page.innerHTML = `
      <div class="result-header">
        <button class="btn-back" id="cs-back">← 返回</button>
        <div class="result-meta" id="cs-meta"></div>
      </div>
      <div class="cs-msg" id="cs-msg" role="status"></div>

      <div class="cs-main" id="cs-gate">
        <form class="cs-card" id="cs-login">
          <h2 id="cs-l-title"></h2>
          <div id="cs-mine" class="cs-mine cs-list"></div>
          <div class="field-group" id="cs-l-codebox"><label class="field-label" for="cs-l-code">課程代碼</label>
            <input class="field-input" id="cs-l-code" list="cs-recent" maxlength="12" autocomplete="off" required>
            <datalist id="cs-recent"></datalist></div>
          <div class="field-group" id="cs-l-pwbox"><label class="field-label" for="cs-l-pw" id="cs-l-pwlabel"></label>
            <input class="field-input" id="cs-l-pw" type="password" autocomplete="current-password"></div>
          <button class="cs-btn primary" id="cs-l-go">開啟</button>
          <button class="btn-text" type="button" id="cs-l-other"></button>
        </form>
        <form class="cs-card" id="cs-create">
          <h2>建立課程</h2>
          <div class="field-group"><label class="field-label" for="cs-c-name">課程名稱</label>
            <input class="field-input" id="cs-c-name" maxlength="60" required></div>
          <div class="field-group"><label class="field-label" for="cs-c-end">課程結束日期</label>
            <input class="field-input" id="cs-c-end" type="date" required></div>
          <div class="field-group" id="cs-c-own" hidden><span class="field-label">使用的頭盔</span>
            <div class="cs-mine" id="cs-c-list" style="margin:0"></div></div>
          <div class="field-group cs-c-typed"><label class="field-label" for="cs-c-serial">第一台頭盔的序號</label>
            <input class="field-input" id="cs-c-serial" autocomplete="off" spellcheck="false" required></div>
          <div class="field-group cs-c-typed"><label class="field-label" for="cs-c-nick">頭盔名稱</label>
            <input class="field-input" id="cs-c-nick" maxlength="30" value="1 號機"></div>
          <div class="field-group"><label class="field-label" for="cs-c-pw">管理密碼（選填，至少 8 個字）</label>
            <input class="field-input" id="cs-c-pw" type="password" minlength="8" autocomplete="new-password"></div>
          <p>留空就不用密碼，知道這個 Email 或課程代碼的人都能看到姓名、修改課程。有設密碼的話請記好，忘記就無法再開啟。</p>
          <button class="cs-btn primary">建立課程</button>
        </form>
      </div>

      <div class="cs-main" id="cs-body" hidden>
        <section class="cs-card" id="cs-print">
          <h2>現場登記</h2>
          <div class="cs-row" style="align-items:flex-start">
            <div class="cs-qr" id="cs-qr"></div>
            <div style="flex:1 1 11rem">
              <p id="cs-qr-hint"></p>
              <div class="cs-row">
                <button class="cs-btn" id="cs-print-btn">列印</button>
                <button class="cs-btn" id="cs-copy">複製網址</button>
                <button class="cs-btn" id="cs-toggle"></button>
              </div>
            </div>
          </div>
        </section>
        <section class="cs-card">
          <h2>頭盔</h2>
          <div class="cs-scroll"><table><tbody id="cs-devices"></tbody></table></div>
          <p id="cs-cur-hint" style="margin:1rem 0 .5rem"></p>
          <button class="cs-btn" id="cs-cur-all" type="button"></button>
          <form class="cs-row" id="cs-dev" style="margin-top:1rem">
            <select class="field-input" id="cs-d-own" aria-label="選擇頭盔" hidden></select>
            <input class="field-input" id="cs-d-serial" placeholder="Email 或序號" aria-label="頭盔的 Email 或序號" autocomplete="off" required>
            <input class="field-input" id="cs-d-nick" placeholder="名稱，例如 2 號機" aria-label="頭盔名稱" maxlength="30">
            <button class="cs-btn">加入頭盔</button>
            <div class="cs-mine" id="cs-d-list" style="flex-basis:100%;margin:0" hidden></div>
          </form>
        </section>
        <section class="cs-card cs-wide">
          <h2>匯入名單</h2>
          <p>每行一個人：姓名,員工編號。可以直接從 Excel 複製貼上，或選擇 CSV 檔。員工編號可以留空；有填的話，同一人參加不同課程會自動沿用同一個代碼。</p>
          <textarea class="field-input" id="cs-text" aria-label="名單" placeholder="王小明,A001&#10;陳大文,A002"></textarea>
          <div class="cs-row" style="margin-top:.75rem">
            <button class="cs-btn primary" id="cs-import">加入名單</button>
            <input type="file" id="cs-file" accept=".csv,.txt" hidden>
            <button class="cs-btn" id="cs-pick">選擇 CSV 檔</button>
          </div>
        </section>
        <section class="cs-card cs-wide">
          <h2>名單 <span id="cs-count" style="color:#94a3b8;font-weight:400"></span>
            <button class="cs-btn" data-do="records" data-code="" style="margin-left:.75rem">查看課程成績</button></h2>
          <div class="cs-scroll"><table>
            <thead><tr><th>代碼</th><th>姓名</th><th>員工編號</th><th>狀態</th><th></th></tr></thead>
            <tbody id="cs-entries"></tbody></table></div>
          <h3 class="cs-sub">新增學員</h3>
          <form class="cs-row" id="cs-late">
            <input class="field-input" id="cs-a-name" placeholder="姓名" aria-label="姓名" maxlength="40" autocomplete="off" required>
            <input class="field-input" id="cs-a-emp" placeholder="員工編號（選填）" aria-label="員工編號（選填）" maxlength="30" autocomplete="off">
            <input class="field-input" id="cs-a-code" placeholder="現有代碼（選填）" aria-label="現有代碼（選填）" maxlength="20" autocomplete="off">
            <button class="cs-btn">新增</button>
          </form>
          <p style="margin:.75rem 0 0">代碼留空會自動產生。舊生要沿用上次的代碼，或替已經先測驗的人補上姓名時，才需要填現有代碼。</p>
        </section>
        <section class="cs-card cs-wide" id="cs-un">
          <h2>未登記的成績 <span id="cs-un-count" style="color:#94a3b8;font-weight:400"></span></h2>
          <p>這些人沒有在頭盔上選名字就測驗了。填上姓名，成績就會歸進這門課程。</p>
          <div id="cs-un-list"></div>
          <p id="cs-un-hint" style="margin:.75rem 0 0"></p>
        </section>
        <section class="cs-card cs-wide">
          <h2>課程設定</h2>
          <form class="cs-row" id="cs-set">
            <input class="field-input" id="cs-s-name" aria-label="課程名稱" maxlength="60" required>
            <input class="field-input" id="cs-s-end" aria-label="結束日期" type="date" required>
            <button class="cs-btn">儲存</button>
            <button class="cs-btn danger" type="button" id="cs-del">刪除課程和名單</button>
          </form>
          <form class="cs-row" id="cs-pw" style="margin-top:1rem">
            <input class="field-input" id="cs-p-new" type="password" aria-label="新的管理密碼" minlength="8" autocomplete="new-password" required>
            <button class="cs-btn" id="cs-p-set"></button>
            <button class="cs-btn" type="button" id="cs-p-clear">取消密碼</button>
          </form>
          <p id="cs-keep" style="margin:1rem 0 0"></p>
        </section>
      </div>`;
    $('page-result').after(page);

    $('cs-c-end').value = taipeiToday();
    $('cs-back').onclick = () => { // 課程 → 課程清單 → 選單
      say('');
      if (!course) { showPage(account ? 'menu' : 'entry'); return; }
      call('logout').catch(() => {});
      close();
      scrollTo(0, 0);
    };
    const login = async () => {
      await call('login', { code: val('cs-l-code'), password: $('cs-l-pw').value });
      picking = '';
      scrollTo(0, 0);
    };
    form('cs-login', login);
    $('cs-l-other').onclick = () => { byCode = !byCode; picking = ''; $('cs-l-code').value = ''; say(''); render(); };
    form('cs-pw', async () => { await call('set_password', { password: $('cs-p-new').value }); return '已設定密碼，下次開啟這門課程要輸入'; });
    click('cs-p-clear', async () => { await call('set_password', { password: '' }); return '已取消密碼，之後開啟這門課程不用輸入'; });
    form('cs-create', async () => {
      await call('create', { name: val('cs-c-name'), end_date: val('cs-c-end'), ...(account ? { account: account.id, headsets: picked() } : { serial_code: val('cs-c-serial'), nickname: val('cs-c-nick') }), password: $('cs-c-pw').value });
      account?.courses.unshift({ code: course.code, name: course.name, end_date: course.end_date, locked: course.locked, ended: false });
      $('cs-c-name').value = '';
      scrollTo(0, 0);
      return `課程已建立，課程代碼是 ${course.code}`;
    });
    form('cs-dev', async () => {
      const list = $('cs-d-list'), nickname = val('cs-d-nick'), who = val('cs-d-serial');
      let send = { serial_code: who };
      if ($('cs-d-own').value) send = { account: account.id, headsets: [$('cs-d-own').value] };
      else if (!list.hidden) send = { account: who, headsets: checked(list) };
      const { data } = await call('add_device', { nickname, ...send });
      if (data.choices) { // 這個 Email 有好幾台，選好再按一次
        list.innerHTML = choices(data.choices);
        list.hidden = false;
        throw new Error('這個 Email 有好幾台頭盔，請勾選要加入的，再按一次「加入頭盔」');
      }
      list.hidden = true;
    }, true);
    $('cs-d-serial').oninput = () => { $('cs-d-list').hidden = true; };
    $('cs-d-own').onchange = () => typed();
    form('cs-late', async () => {
      const name = val('cs-a-name'), before = new Set(course.entries.map(e => e.id));
      await call('add_entries', { entries: [{ code: val('cs-a-code'), name, employee_no: val('cs-a-emp') }] });
      const added = course.entries.find(e => !before.has(e.id));
      $('cs-a-name').focus(); // 方便接著輸入下一位
      return added ? `已新增 ${name}，代碼是 ${added.code}` : `${name} 已經在名單裡`;
    }, true);
    $('cs-un-list').onsubmit = e => {
      e.preventDefault();
      const f = e.target, code = f.dataset.code, name = f.dataset.name || f.elements.name.value.trim();
      run(f.querySelector('button'), async () => {
        await call('claim_records', { code, name, employee_no: f.elements.emp?.value.trim() || '' });
        return `已把 ${code} 的成績歸給 ${name}`;
      });
    };
    form('cs-set', () => call('update', { name: val('cs-s-name'), end_date: val('cs-s-end'), join_open: course.join_open }));
    click('cs-toggle', () => call('update', { name: course.name, end_date: course.end_date, join_open: !course.join_open }));
    click('cs-cur-all', () => call('set_current', { on: $('cs-cur-all').dataset.on === '1' }));
    $('cs-mine').onclick = e => {
      const b = e.target.closest('button');
      if (!b) return;
      $('cs-l-code').value = b.dataset.code;
      $('cs-l-pw').value = '';
      const c = account.courses.find(c => c.code === b.dataset.code);
      if (!c.locked) {
        run(b, async () => { try { await login(); } catch (e) { // 別人剛設了密碼
          if (e.message.includes('密碼')) { c.locked = true; picking = c.code; render(); }
          throw e;
        } });
        return;
      }
      picking = b.dataset.code; // 有密碼：在清單下方輸入
      say('');
      render();
      $('cs-l-pw').focus();
    };
    click('cs-import', async () => {
      const rows = parse($('cs-text').value);
      if (!rows.length) throw new Error('請先輸入名單');
      const before = course.entries.length;
      await call('add_entries', { entries: rows });
      $('cs-text').value = '';
      const added = course.entries.length - before;
      return `已加入 ${added} 人` + (added < rows.length ? `，${rows.length - added} 人已經在名單裡` : '');
    });
    $('cs-pick').onclick = () => $('cs-file').click();
    $('cs-file').onchange = async e => {
      const f = e.target.files[0];
      e.target.value = '';
      if (!f) return;
      const buf = await f.arrayBuffer();
      let text;
      try { text = new TextDecoder('utf-8', { fatal: true }).decode(buf); }
      catch { text = new TextDecoder('big5').decode(buf); } // 台灣版 Excel 直接存的 CSV
      $('cs-text').value = text;
      say(`已讀取 ${parse(text).length} 人，確認後請按「加入名單」`);
    };
    $('cs-print-btn').onclick = () => window.print();
    click('cs-copy', async () => { await navigator.clipboard.writeText(joinUrl()); return '已複製登記網址'; });
    click('cs-del', async () => {
      if ($('cs-del').dataset.sure !== '1') { // 按兩次才刪，不用跳出視窗
        $('cs-del').dataset.sure = '1';
        $('cs-del').textContent = '再按一次確定刪除';
        setTimeout(() => { $('cs-del').dataset.sure = ''; $('cs-del').textContent = '刪除課程和名單'; }, 5000);
        return '';
      }
      await call('delete');
      forget(course.code);
      if (account) account.courses = account.courses.filter(c => c.code !== course.code);
      close();
      return '課程和名單已刪除，成績紀錄不受影響';
    });
    $('page-course').addEventListener('click', e => {
      const b = e.target.closest('button[data-do]');
      if (b?.dataset.do === 'records') run(b, () => showRecords(b.dataset.code));
      else if (b) run(b, () => call(b.dataset.do, { id: +b.dataset.id, on: b.dataset.on === '1' }));
    });

    renderAccount();
    session = sessionStorage.getItem(KEY);
    if (session) call('get').catch(() => {});
    render();
    timer = setInterval(() => { // 現場登記的人會自動出現
      if (session && !document.hidden && $('page-course').classList.contains('active')) call('get').catch(() => {});
    }, 10000);
  }

  // 從 Email 進入時不用輸入序號：列出這個帳號的頭盔，送出的是授權 ID，由後台對應序號
  const usable = () => (account?.licenses || []).filter(l => l.active);
  const picked = () => usable().length === 1 ? [usable()[0].objectId]
    : checked($('cs-c-list'));
  const checked = el => [...el.querySelectorAll('input:checked')].map(i => i.value);
  const headset = l => `${esc(l.serial)}${l.name ? `　${esc(l.name)}` : ''}`;
  const choices = list => list.map(l =>
    `<label class="cs-btn" style="justify-content:flex-start"><input type="checkbox" value="${esc(l.objectId)}" checked>${headset(l)}</label>`).join('');
  function typed() { // 加入頭盔：選「其他頭盔」才出現輸入欄位
    const other = $('cs-d-own').hidden || !$('cs-d-own').value;
    $('cs-d-serial').hidden = !other;
    $('cs-d-serial').required = other;
  }
  function renderAccount() {
    const own = usable();
    document.querySelectorAll('.cs-c-typed').forEach(e => { e.hidden = !!account; });
    $('cs-c-serial').required = !account;
    $('cs-c-own').hidden = !account || own.length === 1;
    $('cs-c-list').innerHTML = choices(own)
      || '<span>這個帳號沒有啟用中的頭盔</span>';
  }

  const val = id => $(id).value.trim();
  const joinUrl = () => new URL(`join.html?c=${course.join_token}`, location.href).href;
  function say(msg, err) { $('cs-msg').textContent = msg; $('cs-msg').classList.toggle('err', !!err); }
  async function run(btn, fn) {
    btn.disabled = true;
    say('');
    try { const m = await fn(); say(typeof m === 'string' ? m : ''); return true; }
    catch (e) { say(e.message, true); return false; }
    finally { btn.disabled = false; }
  }
  const click = (id, fn) => { $(id).onclick = () => run($(id), fn); };
  function form(id, fn, reset) {
    $(id).onsubmit = async e => {
      e.preventDefault();
      const ok = await run(e.submitter || $(id).querySelector('button'), fn);
      if (ok && reset) { $(id).reset(); render(); }
      if (ok) $(id).querySelectorAll('[type=password]').forEach(i => { i.value = ''; });
    };
  }
  function close() {
    session = course = null;
    sessionStorage.removeItem(KEY);
    render();
  }

  // 姓名,員工編號（逗號、Tab、全形逗號都可以）；第一行是標題就略過
  function parse(text) {
    return text.replace(/^\uFEFF/, '').split(/\r?\n/).map(l => l.split(/[,\t，]/).map(c => c.trim().replace(/^"(.*)"$/, '$1').trim()))
      .filter((c, i) => c[0] && !(i === 0 && /^(姓名|name)$/i.test(c[0])))
      .map(c => ({ name: c[0], employee_no: c[1] || '' }));
  }

  async function showRecords(code) {
    const { data } = await call('records', { code });
    if (!data.records.length) throw new Error(code ? '這位測驗者還沒有成績' : '這門課程還沒有成績');
    say('成績分析中，請稍候…');
    clearLog();
    const who = code && course.entries.find(e => e.code === code);
    await window.curveLoadIndex?.([...new Set(data.records.map(r => r.user))]);
    resultFrom = 'course';
    await analyzeRecords(data.records, course.code, who ? who.name : course.name, who ? '所有課程' : '整門課程');
  }

  const attr = v => String(v ?? '').replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`); // 代碼來自頭盔，放進屬性前連引號一起處理
  const span = (a, b) => a === b ? a.slice(0, 16) : `${a.slice(0, 16)} ～ ${b.slice(0, 10) === a.slice(0, 10) ? b.slice(11, 16) : b.slice(0, 16)}`;
  function renderUnclaimed() {
    const list = course.unclaimed, box = $('cs-un-list');
    $('cs-un').hidden = !list.length;
    $('cs-un-count').textContent = `${course.unclaimed_total} 人`;
    $('cs-un-hint').textContent = `只列出從建立課程當天到 ${course.end_date}、用這門課程的頭盔測的成績。同一天有別的課程時，也可能是別場的人，請看時間確認。歸錯時，從名單刪除那個人，成績就會回到這裡。`
      + (course.unclaimed_total > list.length ? `這裡先顯示最新的 ${list.length} 人。` : '');
    const html = list.map(u => `<form class="cs-un" data-code="${attr(u.code)}" data-name="${attr(u.name)}">
      <div><b class="cs-code">${esc(u.code)}</b><b>${esc(span(u.first, u.last))}</b><span>${esc(u.devices.join('、'))}</span><span>${esc(u.scenes.map(s => SCENE_LIST[s] ?? `場景 ${s}`).join('、'))}</span><span>${u.count} 筆</span></div>
      <div class="cs-row" style="margin:0">${u.name ? `<button class="cs-btn">歸給名單裡的 ${esc(u.name)}</button>` : `
        <input class="field-input" name="name" placeholder="姓名" aria-label="${attr(u.code)} 的姓名" maxlength="40" autocomplete="off" required>
        <input class="field-input" name="emp" placeholder="員工編號（選填）" aria-label="${attr(u.code)} 的員工編號" maxlength="30" autocomplete="off">
        <button class="cs-btn">歸進課程</button>`}</div></form>`).join('');
    if (box.dataset.now === html) return;
    // 有新成績進來時，保留其他列正在輸入的內容
    const key = i => `${i.form.dataset.code}|${i.name}`, typed = {}, at = document.activeElement;
    const focus = box.contains(at) && at.form && at.name ? [key(at), at.selectionStart] : null;
    box.querySelectorAll('input').forEach(i => { typed[key(i)] = i.value; });
    box.innerHTML = html;
    box.dataset.now = html;
    box.querySelectorAll('input').forEach(i => {
      i.value = typed[key(i)] || '';
      if (focus && focus[0] === key(i)) { i.focus({ preventScroll: true }); i.setSelectionRange(focus[1], focus[1]); }
    });
  }

  const CURRENT = {
    this: '<span class="badge badge-pass">使用這門課程</span>',
    other: '<span style="color:var(--warn)">正在用另一門課程，不會顯示這份名單</span>',
    all: '<span style="color:#94a3b8">顯示所有課程</span>',
  };
  const STATUS = { waiting: ['等候中', 'badge-neutral'], testing: ['測驗中', 'badge-pass'], done: ['已完成', 'badge-pass'] };
  function render() {
    if (!$('page-course')) return;
    $('cs-gate').hidden = !!course;
    $('cs-body').hidden = !course;
    $('cs-recent').innerHTML = recent().map(c => `<option value="${esc(c.code)}">${esc(c.name)}</option>`).join('');
    const mine = account?.courses || [];
    const list = !!account && !byCode; // 從 Email 進入先看清單，教官直接用代碼
    $('cs-l-title').textContent = list ? '課程清單' : '用代碼開啟課程';
    $('cs-mine').hidden = !list;
    $('cs-mine').innerHTML = mine.map(c => `<button type="button" class="cs-btn" data-code="${esc(c.code)}" aria-pressed="${c.code === picking}">
      <b>${esc(c.name)}</b><span>${c.locked ? '要密碼・' : ''}${c.ended ? '已結束' : `到 ${esc(c.end_date)}`}</span></button>`).join('')
      || '<p style="margin:0">還沒有課程，請用「建立課程」新增第一門。</p>';
    $('cs-l-codebox').hidden = list;
    $('cs-l-code').required = !list;
    $('cs-l-pwbox').hidden = $('cs-l-go').hidden = list && !picking;
    $('cs-l-pw').required = list && !!picking;
    $('cs-l-pwlabel').textContent = list ? `「${mine.find(c => c.code === picking)?.name || ''}」的管理密碼` : '管理密碼（沒有設定就留空）';
    $('cs-l-other').hidden = !account;
    $('cs-l-other').textContent = list ? '用課程代碼開啟其他課程' : '回到課程清單';
    if (!course) { $('cs-meta').innerHTML = ''; return; }

    $('cs-meta').innerHTML = `
      <div class="meta-chip">課程：<span>${esc(course.name)}</span></div>
      <div class="meta-chip">代碼：<span>${esc(course.code)}</span></div>
      <div class="meta-chip">到 <span>${esc(course.end_date)}</span></div>`;

    if (window.qrcode && $('cs-qr').dataset.url !== joinUrl()) {
      const q = qrcode(0, 'M');
      q.addData(joinUrl());
      q.make();
      $('cs-qr').innerHTML = q.createSvgTag({ scalable: true, margin: 0 });
      $('cs-qr').dataset.url = joinUrl();
    }
    $('cs-qr').style.opacity = course.join_open ? 1 : .15;
    $('cs-qr-hint').textContent = course.join_open
      ? '測驗者用自己的手機掃描，填好後名字會出現在這門課程的頭盔裡。'
      : '現場登記已暫停，掃描後無法填寫。';
    $('cs-toggle').textContent = course.join_open ? '暫停登記' : '開放登記';

    $('cs-devices').innerHTML = course.devices.map(d => `<tr><td class="cs-dev">
      <div class="cs-row"><b>${esc(d.nickname)}</b><span class="cs-code">${esc(d.serial)}</span>${CURRENT[d.current]}</div>
      ${d.linked ? '' : '<p style="color:var(--warn);margin:.4rem 0 0">尚未連結：請先在頭盔登入這組序號，再按「重新連結」</p>'}
      <div class="cs-row"><button class="cs-btn" data-do="set_current" data-on="${d.current === 'this' ? 0 : 1}" data-id="${d.id}">${d.current === 'this' ? '取消指定' : '改用這門課程'}</button><button class="cs-btn" data-do="relink_device" data-id="${d.id}">重新連結</button><button class="cs-btn danger" data-do="delete_device" data-id="${d.id}">移除</button></div>
    </td></tr>`).join('') || '<tr><td>還沒有頭盔，請在下方加入。</td></tr>';

    const rest = usable().filter(l => !course.devices.some(d => d.license === l.objectId));
    const options = rest.map(l => `<option value="${esc(l.objectId)}">${headset(l)}</option>`).join('') + '<option value="">用 Email 或序號加入其他頭盔…</option>';
    if ($('cs-d-own').dataset.now !== options) { // 沒有變就不動，才不會蓋掉正在選的
      $('cs-d-own').innerHTML = $('cs-d-own').dataset.now = options;
    }
    $('cs-d-own').hidden = !rest.length;
    typed();

    const allThis = course.devices.every(d => d.current === 'this');
    $('cs-cur-all').hidden = course.devices.length < 2;
    $('cs-cur-all').dataset.on = allThis ? 0 : 1;
    $('cs-cur-all').textContent = allThis ? '全部取消指定' : '全部頭盔改用這門課程';
    $('cs-cur-hint').textContent = '同一天有好幾場時，在換場前按「改用這門課程」，頭盔就只顯示這一場的名單。沒有指定時，會顯示所有進行中課程的名單。';

    const nick = Object.fromEntries(course.devices.map(d => [d.id, d.nickname]));
    $('cs-count').textContent = `${course.entries.length} 人`;
    $('cs-entries').innerHTML = course.entries.map(e => {
      const [label, cls] = STATUS[e.status] || STATUS.waiting;
      const at = e.status !== 'waiting' && nick[e.device_row] ? `（${esc(nick[e.device_row])}）` : '';
      return `<tr><td class="cs-code">${esc(e.code)}</td><td>${esc(e.name)}</td><td>${esc(e.employee_no) || '—'}</td>
        <td><span class="badge ${cls}">${label}</span>${at}</td>
        <td class="act"><button class="cs-btn" data-do="records" data-code="${esc(e.code)}">成績</button>${e.status === 'waiting' ? '' : `<button class="cs-btn" data-do="reset_entry" data-id="${e.id}">重設</button>`}<button class="cs-btn danger" data-do="delete_entry" data-id="${e.id}">刪除</button></td></tr>`;
    }).join('') || '<tr><td colspan="5">還沒有人。可以匯入名單，或讓測驗者掃描 QR code 登記。</td></tr>';

    // 正在輸入時不要蓋掉
    renderUnclaimed();
    if (!$('cs-set').contains(document.activeElement)) {
      $('cs-s-name').value = course.name;
      $('cs-s-end').value = course.end_date;
    }
    $('cs-p-new').placeholder = course.locked ? '更換管理密碼（至少 8 個字）' : '目前不用密碼。要設定請輸入至少 8 個字';
    $('cs-p-set').textContent = course.locked ? '更換密碼' : '設定密碼';
    $('cs-p-clear').hidden = !course.locked;
    $('cs-keep').textContent = course.delete_date
      ? `姓名和員工編號會在 ${course.delete_date} 自動刪除，成績紀錄會保留。`
      : '姓名和員工編號不會自動刪除。不再需要時，請按「刪除課程和名單」，成績紀錄會保留。';
  }
})();
