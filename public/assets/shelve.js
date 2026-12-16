'use strict';
// 本棚を選び、バーコードを次々に読み取って、その本棚に入れていく
{
  const UNSET = '（未設定）';
  const view = $('shelve-view'), message = $('shelve-message'), select = $('shelve-shelf'), list = $('shelve-list');
  let shelves = [], moved = 0, wake = null;
  let queue = Promise.resolve();   // 読み取った順に1冊ずつ処理する

  const say = (text, isError = false) => {
    message.textContent = text;
    message.classList.toggle('error', isError);
  };
  const scanner = createScanner({ video: $('shelve-video'), light: $('shelve-light'), say(text, isError = false) {
    say(text, isError);
    if (isError) showCamera(false);
  } });

  const pane = backableDialog($('shelve'), {
    onClose() {
      stopCamera();
      wake?.release().catch(() => null);
      wake = null;
      queue.then(loadMeta).then(loadBooks).catch(e => toast(e.message));
    },
  });

  function showCamera(on) {
    view.hidden = !on;
    $('shelve-resume').hidden = on || !select.value;
  }
  function startCamera() {
    showCamera(true);
    scanner.start(isbn => add(isbn), { continuous: true });
  }
  function stopCamera() {
    scanner.stop();
    $('shelve-light').hidden = true;
    showCamera(false);
  }

  function feedback(ok) {
    beep(ok);
    view.classList.remove('ok', 'ng');
    void view.offsetWidth;   // 続けて読んだときも、枠の色をもう一度光らせる
    view.classList.add(ok ? 'ok' : 'ng');
  }

  function add(isbn) {
    const shelf = shelves.find(s => String(s.id) === select.value);
    if (!shelf) return;
    const row = el('li');
    queue = queue.then(() => shelve(row, isbn, shelf, false));
  }

  function show(row, kind, title, text, ...buttons) {
    row.className = kind;
    row.replaceChildren(el('span', {}, el('strong', { textContent: title }), el('small', { textContent: text })), ...buttons);
    if (!row.isConnected) list.prepend(row);
    while (list.children.length > 100) list.lastElementChild.remove();
  }

  function action(text, run) {
    const b = el('button', { type: 'button', textContent: text });
    b.addEventListener('click', () => {
      b.disabled = true;
      queue = queue.then(run);
    });
    return b;
  }

  function done(row, title, text) {
    moved++;
    $('shelve-count').textContent = `${moved}冊を入れました`;
    $('shelve-count').hidden = false;
    show(row, 'ok', title, text);
    feedback(true);
  }

  async function shelve(row, isbn, shelf, addCopy) {
    const again = () => shelve(row, isbn, shelf, true);
    let r;
    try {
      r = await api('shelve', { body: { isbn, shelf_id: shelf.id, add: addCopy } });
    } catch (e) {
      show(row, 'ng', isbn, e.message, action('もう一度', () => shelve(row, isbn, shelf, addCopy)));
      feedback(false);
      return;
    }
    const to = `「${shelf.name}」`;
    switch (r.result) {
      case 'moved': done(row, r.title, `${r.from ? `「${r.from}」から` : ''}${to}に入れました`); return;
      case 'added': done(row, r.title, `所有を追加して${to}に入れました`); return;
      case 'already':
        show(row, 'same', r.title, `すでに${to}にあります`);
        feedback(true);
        return;
      case 'digital': show(row, 'ng', r.title, 'Kindleだけで持っていることになっています', action(`紙の本も追加して${to}に入れる`, again)); break;
      case 'sold': show(row, 'ng', r.title, '売却済みになっています', action(`所有を追加して${to}に入れる`, again)); break;
      case 'unowned': show(row, 'ng', r.title, '持っていない本になっています', action(`所有を追加して${to}に入れる`, again)); break;
      case 'multiple': show(row, 'ng', r.title, `紙の本を複数持っています（${r.shelves.join('、')}）。本の編集画面で変更してください`); break;
      case 'unknown': lookUp(row, r.isbn13, shelf); break;
    }
    feedback(false);
  }

  // 未登録の本。書誌を調べて見せ、ボタンで登録できるようにする。待っている間も読み取りは続けられる
  async function lookUp(row, isbn, shelf) {
    show(row, 'ng', `ISBN ${isbn}`, 'まだ登録していない本です。本の情報を調べています…');
    let r;
    try {
      r = await api('ndl', { params: { isbn, quick: 1 } });
    } catch (e) {
      show(row, 'ng', `ISBN ${isbn}`, `まだ登録していない本です。${e.message}`, action('もう一度調べる', () => { lookUp(row, isbn, shelf); }));
      return;
    }
    const f = r.fields;
    const detail = ['まだ登録していない本です', [f.author, f.publisher, f.published_year].filter(Boolean).join(' / '),
      r.family.length ? `${r.family.join('、')}の本棚にあります` : ''].filter(Boolean).join('。');
    const register = async () => {
      try {
        await api('save', { body: { id: 0, book: { ...f, isbn13: isbn, reading_status: 'tsundoku' }, copies: [{ id: '', status: 'owned', shelf_id: shelf.id }], logs: [] } });
        done(row, f.title, `積読として登録し、「${shelf.name}」に入れました`);
      } catch (e) {
        show(row, 'ng', f.title, e.message, action('もう一度', register));
        feedback(false);
      }
    };
    show(row, 'ng', f.title, detail, action(`登録して「${shelf.name}」に入れる`, register));
  }

  $('shelve-open').addEventListener('click', async () => {
    $('account').open = false;
    prepareSound();
    try {
      shelves = (await api('meta')).shelves.filter(s => s.name !== UNSET && !s.is_digital);
    } catch (e) {
      toast(e.message);
      return;
    }
    // 前と違う棚に入れてしまわないよう、本棚は毎回選んでもらう
    setOptions(select, [['', '本棚を選んでください'], ...shelves.map(s => [s.id, s.name])]);
    select.value = '';
    moved = 0;
    $('shelve-count').hidden = $('shelve-form').hidden = true;
    list.replaceChildren();
    showCamera(false);
    say(shelves.length ? '本棚を選ぶと、カメラが始まります。' : '先に「本棚を整理」で本棚を追加してください。');
    pane.open();
    navigator.wakeLock?.request('screen').then(w => { wake = w; }, () => null);   // 作業中に画面が暗くならないように
  });

  select.addEventListener('change', () => {
    $('shelve-form').hidden = !select.value;
    if (!select.value) { stopCamera(); say('本棚を選ぶと、カメラが始まります。'); }
    else if (!scanner.isRunning()) startCamera();
  });
  $('shelve-resume').addEventListener('click', startCamera);
  $('shelve-close').addEventListener('click', pane.request);
  $('shelve-form').addEventListener('submit', e => {
    e.preventDefault();
    const input = $('shelve-isbn'), isbn = input.value.trim();
    if (!isbn) return;
    input.value = '';
    add(isbn);
  });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden || !scanner.isRunning()) return;
    stopCamera();
    say('カメラを止めました。「カメラを開始」を押すと続けられます。');
  });
}
