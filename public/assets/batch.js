'use strict';
// バーコードを次々に読み取り、確認画面で本棚やジャンルなどを直してから、まとめて登録する。
// 読み取った本は端末に一時保存し、閉じたりアプリを切り替えたりしても消えないようにする
{
  const UNSET = '（未設定）';
  const view = $('batch-view'), message = $('batch-message'), scanList = $('batch-scan-list'), checkList = $('batch-check-list');
  /**
   * 読み取った本。{ isbn, state: loading|ok|error, error, fields, registered, family,
   *                 checked, shelf_id, reading_status, genre_id, format, failed, done }
   */
  let items = [];
  let shelves = [], step = 'scan', wake = null, registering = false, changed = false;
  let lookups = Promise.resolve();   // 本の情報は1冊ずつ順に調べる
  const rows = new Map();            // 本 → 今の画面に出している行

  const storeKey = () => `batch:${meta.me}`;
  const say = (text, isError = false) => {
    message.textContent = text;
    message.classList.toggle('error', isError);
  };
  const status = text => { $('batch-status').textContent = text; };
  const scanner = createScanner({ video: $('batch-video'), light: $('batch-light'), say(text, isError = false) {
    say(text, isError);
    if (isError) showCamera(false);
  } });

  const pane = backableDialog($('batch'), {
    canClose: () => !registering,
    onClose() {
      stopCamera();
      wake?.release().catch(() => null);
      wake = null;
      if (changed) loadMeta().then(loadBooks).catch(e => toast(e.message));
      changed = false;
    },
  });

  function save() {
    const keep = items.filter(i => !i.done);
    if (keep.length) localStorage.setItem(storeKey(), JSON.stringify(keep));
    else localStorage.removeItem(storeKey());
  }

  // ---- カメラ ----
  function showCamera(on) {
    view.hidden = !on;
    $('batch-resume').hidden = on;
  }
  function startCamera() {
    showCamera(true);
    scanner.start(add, { continuous: true });
  }
  function stopCamera() {
    scanner.stop();
    $('batch-light').hidden = true;
    showCamera(false);
  }
  function feedback(ok) {
    beep(ok);
    view.classList.remove('ok', 'ng');
    void view.offsetWidth;   // 続けて読んだときも、枠の色をもう一度光らせる
    view.classList.add(ok ? 'ok' : 'ng');
  }

  /** 手で入力したISBN（10桁・ハイフン付きも可）を13桁にする。正しくなければ null */
  function toIsbn13(text) {
    const s = text.normalize('NFKC').replace(/[^\dXx]/g, '').toUpperCase();
    if (/^97[89]\d{10}$/.test(s)) return s;
    if (!/^\d{9}[\dX]$/.test(s)) return null;
    const body = '978' + s.slice(0, 9);
    const sum = [...body].reduce((n, d, i) => n + Number(d) * (i % 2 ? 3 : 1), 0);
    return body + (10 - sum % 10) % 10;
  }

  // ---- 読み取った本を足す・外す・調べる ----
  const defaultShelf = () => (shelves.find(s => String(s.id) === localStorage.getItem(lastShelfKey())) ?? shelves[0]).id;
  const titleOf = i => i.fields?.title || `ISBN ${i.isbn}`;
  const targets = () => items.filter(i => i.checked && !i.registered && !i.done);

  function add(isbn) {
    const same = items.find(i => i.isbn === isbn && !i.done);
    if (same) {
      feedback(true);
      status(`「${titleOf(same)}」は読み取り済みです`);
      return;
    }
    const item = { isbn, state: 'loading', checked: true, shelf_id: defaultShelf(), reading_status: 'tsundoku', genre_id: '', format: '' };
    items.push(item);
    feedback(true);
    status('');
    save();
    lookUp(item);
  }

  function removeItem(item) {
    items = items.filter(i => i !== item);
    rows.get(item)?.remove();
    rows.delete(item);
    save();
    updateCounts();
  }

  function lookUp(item) {
    Object.assign(item, { state: 'loading', error: '' });
    renderItem(item);
    lookups = lookups.then(async () => {
      if (!items.includes(item)) return;   // 待つ間に外された
      try {
        const r = await api('ndl', { params: { isbn: item.isbn, quick: 1 } });
        Object.assign(item, { state: 'ok', fields: r.fields, registered: r.registered, family: r.family });
        // 確認画面で先に選んでいた値は残す
        if (item.genre_id === '') item.genre_id = r.fields.genre_id ?? '';
        if (item.format === '') item.format = r.fields.format ?? '';
        if (r.registered) {
          item.checked = false;
          if (step === 'scan') { beep(false); status(`「${r.registered}」は登録済みなので対象外です`); }
        }
      } catch (e) {
        Object.assign(item, { state: 'error', error: e.message });
        item.fields ??= { title: '' };
      }
      if (!items.includes(item)) return;
      save();
      renderItem(item);
    });
  }

  // ---- 表示 ----
  function detail(item) {
    if (item.state === 'loading') return '本の情報を調べています…';
    if (item.state === 'error') return `${item.error}。タイトルを入力すれば登録できます`;
    const f = item.fields;
    return [[f.author, f.publisher, f.published_year].filter(Boolean).join(' / '),
      item.registered ? '登録済みなので対象外です' : '',
      item.family?.length ? `${item.family.join('、')}の本棚にあります` : ''].filter(Boolean).join('。');
  }
  const heading = item => el('span', {}, el('strong', { textContent: titleOf(item) }), el('small', { textContent: detail(item) }));

  function scanRow(item) {
    const remove = el('button', { type: 'button', textContent: '外す', onclick: () => removeItem(item) });
    remove.setAttribute('aria-label', `「${titleOf(item)}」を外す`);
    return el('li', { className: item.registered || item.state === 'error' ? 'ng' : item.state === 'ok' ? 'ok' : '' },
      heading(item), remove);
  }

  const shelfOptions = () => shelves.map(s => [s.id, s.name]);
  const statusOptions = () => Object.entries(meta.statuses);
  const genreOptions = () => [['', '未設定'], ...meta.genres.map(g => [g.id, g.name])];
  const formatOptions = () => [['', '未設定'], ...Object.entries(meta.formats)];

  function checkRow(item) {
    const li = el('li');
    if (item.done) {
      li.className = 'done';
      li.append(el('span', {}, el('strong', { textContent: titleOf(item) }), el('small', { textContent: '登録しました' })));
      return li;
    }
    const excluded = Boolean(item.registered);
    const box = el('input', { type: 'checkbox', checked: item.checked && !excluded, disabled: excluded || registering });
    box.addEventListener('change', () => {
      item.checked = box.checked;
      li.classList.toggle('unpicked', !box.checked);
      save();
      updateCounts();
    });
    li.className = [item.failed ? 'failed' : '', item.checked && !excluded ? '' : 'unpicked'].join(' ').trim();
    li.append(el('label', { className: 'batch-pick' }, box, heading(item)));
    if (excluded) return li;

    if (item.state === 'error') {
      const title = el('input', { value: item.fields.title ?? '', autocomplete: 'off' });
      title.addEventListener('input', () => { item.fields.title = title.value; save(); });
      li.append(el('div', { className: 'batch-title' }, el('label', {}, 'タイトル', title),
        el('button', { type: 'button', textContent: 'もう一度調べる', onclick: () => lookUp(item) })));
    }
    const pick = (text, key, options) => {
      const s = el('select', { disabled: registering });
      setOptions(s, options);
      s.value = String(item[key] ?? '');
      s.addEventListener('change', () => { item[key] = s.value; save(); });
      return el('label', {}, text, s);
    };
    li.append(el('div', { className: 'batch-fields' },
      pick('本棚', 'shelf_id', shelfOptions()), pick('読書状況', 'reading_status', statusOptions()),
      pick('ジャンル', 'genre_id', genreOptions()), pick('形態', 'format', formatOptions())));
    if (item.failed) li.append(el('p', { className: 'error', textContent: item.failed }));
    return li;
  }

  const rowFor = item => step === 'scan' ? scanRow(item) : checkRow(item);
  function renderItem(item) {
    const li = rowFor(item), old = rows.get(item);
    if (old) old.replaceWith(li);
    else if (step === 'scan') scanList.prepend(li);
    else return;
    rows.set(item, li);
    updateCounts();
  }
  function renderList() {
    rows.clear();
    const order = step === 'scan' ? [...items].reverse() : items;   // 読み取り中は新しい順、確認は読み取った順
    (step === 'scan' ? scanList : checkList).replaceChildren(...order.map(item => {
      const li = rowFor(item);
      rows.set(item, li);
      return li;
    }));
    updateCounts();
  }

  function updateCounts() {
    const n = items.filter(i => !i.done).length, t = targets().length;
    $('batch-next').textContent = `確認へ進む（${n}冊）`;
    $('batch-next').disabled = !n;
    $('batch-register').textContent = `${t}冊を登録する`;
    $('batch-register').disabled = !t || registering;
    $('batch-register').hidden = step !== 'check' || (!t && items.some(i => i.done));
  }

  function showStep(s) {
    step = s;
    if (s === 'scan') items = items.filter(i => !i.done);
    $('batch-heading').textContent = s === 'scan' ? 'まとめて登録（1/2 読み取り）' : 'まとめて登録（2/2 確認）';
    $('batch-scan').hidden = $('batch-next').hidden = s !== 'scan';
    $('batch-check').hidden = $('batch-back').hidden = s !== 'check';
    status('');
    renderList();
    if (s === 'scan') startCamera();
    else { stopCamera(); $('batch-check').scrollTop = 0; }
  }

  // ---- 登録 ----
  async function register() {
    const list = targets();
    if (list.some(i => i.state === 'loading')) { status('本の情報を調べている本があります。少し待ってから押してください。'); return; }
    const noTitle = list.find(i => !i.fields?.title?.trim());
    if (noTitle) {
      status(`タイトルが入っていない本があります（ISBN ${noTitle.isbn}）`);
      rows.get(noTitle)?.querySelector('.batch-title input')?.focus();
      return;
    }
    registering = true;
    renderList();
    let ok = 0, ng = 0;
    for (const item of list) {
      status(`登録しています… ${ok + ng + 1}/${list.length}`);
      try {
        await api('save', { body: {
          id: 0,
          book: { ...item.fields, isbn13: item.isbn, reading_status: item.reading_status, genre_id: item.genre_id, format: item.format },
          copies: [{ id: '', status: 'owned', shelf_id: item.shelf_id }],
          logs: [],
        } });
        Object.assign(item, { done: true, failed: '' });
        ok++;
        changed = true;
      } catch (e) {
        item.failed = e.message;
        ng++;
      }
      save();
      renderItem(item);
    }
    registering = false;
    if (!ng) {
      // 対象外にした本も含めて、読み取った一覧は空にする
      items = items.filter(i => i.done);
      save();
    }
    renderList();
    status(`${ok}冊を登録しました` + (ng ? `。${ng}冊は登録できませんでした（理由は各行に表示）` : ''));
    feedback(!ng);
  }

  // ---- 画面の操作 ----
  $('batch-open').addEventListener('click', async () => {
    $('account').open = false;
    prepareSound();
    try {
      shelves = (await api('meta')).shelves.filter(s => s.name !== UNSET && !s.is_digital);
    } catch (e) {
      toast(e.message);
      return;
    }
    if (!shelves.length) { toast('先に「本棚を整理」で本棚を追加してください'); return; }
    // 共通で入れる値。「変えない」以外を選んだ項目だけ反映する
    setOptions($('batch-shelf'), [['', '変えない'], ...shelfOptions()]);
    setOptions($('batch-status-all'), [['', '変えない'], ...statusOptions()]);
    setOptions($('batch-genre'), [['', '変えない'], ['none', '未設定'], ...meta.genres.map(g => [g.id, g.name])]);
    setOptions($('batch-format'), [['', '変えない'], ['none', '未設定'], ...Object.entries(meta.formats)]);
    for (const id of ['batch-shelf', 'batch-status-all', 'batch-genre', 'batch-format']) $(id).value = '';

    // 前回の続き。消えた本棚を選んでいた本は、いつもの本棚に戻す
    try { items = JSON.parse(localStorage.getItem(storeKey()) || '[]'); } catch { items = []; }
    if (!Array.isArray(items)) items = [];
    for (const i of items) {
      if (!shelves.some(s => String(s.id) === String(i.shelf_id))) i.shelf_id = defaultShelf();
      i.failed = '';
    }
    pane.open();
    navigator.wakeLock?.request('screen').then(w => { wake = w; }, () => null);   // 作業中に画面が暗くならないように
    showStep('scan');
    for (const i of items) if (i.state === 'loading') lookUp(i);
    if (items.length) status(`前回読み取った${items.length}冊が残っています。続けて読み取れます`);
  });

  $('batch-close').addEventListener('click', pane.request);
  $('batch-resume').addEventListener('click', startCamera);
  $('batch-next').addEventListener('click', () => showStep('check'));
  $('batch-back').addEventListener('click', () => { if (!registering) showStep('scan'); });
  $('batch-register').addEventListener('click', () => { if (!registering) register(); });
  $('batch-form').addEventListener('submit', e => {
    e.preventDefault();
    const input = $('batch-isbn');
    if (!input.value.trim()) return;
    const isbn = toIsbn13(input.value);
    if (!isbn) { say('ISBNが正しくありません。数字を確認してください。', true); return; }
    input.value = '';
    add(isbn);
  });
  $('batch-apply').addEventListener('click', () => {
    const set = {};
    for (const [key, id] of [['shelf_id', 'batch-shelf'], ['reading_status', 'batch-status-all'], ['genre_id', 'batch-genre'], ['format', 'batch-format']]) {
      const v = $(id).value;
      if (v) set[key] = v === 'none' ? '' : v;
    }
    if (!Object.keys(set).length) { status('反映する値を選んでください'); return; }
    const list = targets();
    for (const i of list) Object.assign(i, set);
    save();
    renderList();
    status(`チェックした${list.length}冊に反映しました`);
  });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden || !scanner.isRunning()) return;
    stopCamera();
    say('カメラを止めました。「カメラを開始」を押すと続けられます。');
  });
}
