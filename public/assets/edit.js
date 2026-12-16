'use strict';
// 1冊ごとの編集画面。app.js の api / el / setOptions / pairs / meta / toast / loadBooks を使う
const editDialog = $('edit');
const editForm = $('edit-form');
const BOOK_FIELDS = ['title', 'series_name', 'series_no', 'author', 'publisher', 'published_year', 'isbn13', 'pages', 'series',
  'format', 'genre_id', 'reading_status', 'rating', 'review', 'memo'];
let editing = null;      // サーバーから受け取った本
let savedState = '';     // 未保存の変更があるかの比較用
let scanning = false;    // カメラで続けて登録している
let listStale = false;   // 続けて登録した本が、まだ一覧に出ていない
const isNew = () => editing !== null && !editing.book.id;

const field = name => editForm.elements[name];

function removeButton(label) {
  const b = el('button', { type: 'button', className: 'remove own', textContent: '削除' });
  b.setAttribute('aria-label', label);
  b.addEventListener('click', () => b.parentElement.remove());
  return b;
}

function copyRow(c = {}) {
  const status = el('select', { className: 'copy-status', ariaLabel: '所有の状態' });
  const shelf = el('select', { className: 'copy-shelf', ariaLabel: '本棚' });
  setOptions(status, Object.entries(meta.copy_statuses));
  setOptions(shelf, [['', '本棚を選ぶ'], ...pairs.shelf()]);
  status.value = c.status || 'owned';
  shelf.value = c.shelf_id ?? '';
  const sync = () => { shelf.hidden = status.value !== 'owned'; };
  status.addEventListener('change', sync);
  sync();
  const row = el('div', { className: 'row' }, status, shelf, removeButton('この所有を削除'));
  row.dataset.id = c.id || '';
  return row;
}

function logRow(l = {}) {
  const start = el('input', { type: 'date', className: 'log-start', value: l.started_on || '' });
  const end = el('input', { type: 'date', className: 'log-end', value: l.finished_on || '' });
  const row = el('div', { className: 'row' },
    el('label', {}, '開始', start), el('label', {}, '読了', end), removeButton('この読書記録を削除'));
  row.dataset.id = l.id || '';
  return row;
}

function formData() {
  return {
    id: editing.book.id,
    book: Object.fromEntries(BOOK_FIELDS.map(k => [k, field(k).value])),
    copies: [...$('copies').children].map(r => ({
      id: r.dataset.id,
      status: r.querySelector('.copy-status').value,
      shelf_id: r.querySelector('.copy-shelf').value,
    })),
    logs: [...$('logs').children].map(r => ({
      id: r.dataset.id,
      started_on: r.querySelector('.log-start').value,
      finished_on: r.querySelector('.log-end').value,
    })),
  };
}
const isDirty = () => editing !== null && JSON.stringify(formData()) !== savedState;

function showEditError(text) {
  $('edit-error').textContent = text;
  $('edit-error').hidden = !text;
}

function fillForm(data) {
  editing = data;
  const b = data.book;
  setOptions(field('format'), [['', '未設定'], ...pairs.format()]);
  setOptions(field('genre_id'), [['', '未設定'], ...pairs.genre()]);
  setOptions(field('reading_status'), pairs.status());
  for (const k of BOOK_FIELDS) field(k).value = b[k] ?? '';
  $('copies').replaceChildren(...data.copies.map(copyRow));
  $('logs').replaceChildren(...data.logs.map(logRow));
  $('edit-tags').textContent = data.tags.length ? `タグ: ${data.tags.join('、')}` : '';
  $('paper-note').hidden = !Number(b.needs_paper_isbn);
  $('ndl-result').replaceChildren();
  $('finder-result').replaceChildren();
  $('finder-word').value = data.search_word;
  showEditError('');
  updateAmazon();
  // 家族の本は見るだけ。変更のボタンは .own で隠す
  $('edit-heading').textContent = isNew() ? '本を登録' : isMine() ? '本の編集' : '本の情報（閲覧のみ）';
  $('save').textContent = isNew() ? '登録する' : '保存する';
  editDialog.classList.toggle('new', isNew());
  // 登録のときは、本を選んだらすぐ本棚を選べるように「所有」を上に置く
  $(isNew() ? 'info-part' : 'reading-part').before($('copies-part'));
  $('new-word').value = $('new-author').value = '';
  $('new-result').replaceChildren();
  for (const e of editForm.elements) {
    if (e.tagName === 'SELECT') e.disabled = !isMine();
    else if (e.tagName !== 'BUTTON') e.readOnly = !isMine();
  }
  savedState = JSON.stringify(formData());
}

// ---- 開く・閉じる（スマホの「戻る」でも閉じられるよう、履歴を1つ積む） ----
let opening = false;
async function openEdit(id) {
  if (opening || editDialog.open) return;
  opening = true;
  try {
    fillForm(await api('book', { params: { id } }));
    history.pushState({ edit: id }, '');
    editDialog.showModal();
    $('edit-body').scrollTop = 0;
  } catch (e) {
    toast(e.message);
  } finally {
    opening = false;
  }
}

// 新しい本。本棚は、最後に登録したときと同じものを選んでおく
const lastShelfKey = () => `lastShelf:${meta.me}`;
function blankBook() {
  const last = meta.shelves.find(s => String(s.id) === localStorage.getItem(lastShelfKey()));
  return { book: { id: 0, reading_status: 'tsundoku' }, copies: [{ status: 'owned', shelf_id: last?.id }], logs: [], tags: [], search_word: '' };
}

/** 新しい本の画面を開く。isbn があれば、その本の情報を取りに行った状態で開く */
function openNew(isbn = '') {
  if (opening || editDialog.open || !isMine()) return;
  fillForm(blankBook());
  history.pushState({ edit: 0 }, '');
  editDialog.showModal();
  $('edit-body').scrollTop = 0;
  scanning = false;
  if (isbn) {
    $('new-word').value = isbn;
    fillFromIsbn(isbn);
  } else {
    focusWord();
  }
}
$('add-book').addEventListener('click', () => openNew());

// スマホでは、入力欄を選ぶとキーボードが画面を覆ってしまうので選ばない
function focusWord() {
  if (matchMedia('(pointer: fine)').matches) $('new-word').focus();
}

const canClose = () => !isDirty() || confirm('保存していない変更があります。保存せずに閉じますか？');

function finishClose() {
  ndlJob?.abort();
  editing = null;
  editDialog.close();
  if (listStale) {
    listStale = false;
    loadMeta().then(loadBooks).catch(e => toast(e.message));
  }
}

// 閉じるボタンとEsc。確認が済んでから閉じ、積んだ履歴を戻す
function requestClose() {
  if (!editDialog.open || !canClose()) return;
  finishClose();
  history.back();
}

// ブラウザの「戻る」。履歴はもう戻っているので、閉じないときは積み直す
addEventListener('popstate', () => {
  if (!editDialog.open) return;
  if (camera.isOpen()) {   // 「戻る」でカメラだけを閉じる
    camera.close();
    history.pushState({ edit: editing.book.id }, '');
    return;
  }
  if (canClose()) finishClose();
  else history.pushState({ edit: editing.book.id }, '');
});

// Escの連打では cancel を止めてもブラウザが閉じてしまうため、キー入力の段階で受け取る
editDialog.addEventListener('keydown', e => {
  if (e.key !== 'Escape' || e.isComposing) return;
  e.preventDefault();
  if (!e.repeat) requestClose();
});
editDialog.addEventListener('cancel', e => { e.preventDefault(); requestClose(); });
// それでも強制的に閉じられたときは、入力内容を失わないよう開き直す
editDialog.addEventListener('close', () => { if (editing !== null) editDialog.showModal(); });
$('edit-close').addEventListener('click', requestClose);
addEventListener('beforeunload', e => { if (isDirty()) e.preventDefault(); });

function closeAfterChange(message) {
  return new Promise(resolve => {
    savedState = JSON.stringify(formData());
    addEventListener('popstate', async () => {
      await loadMeta();
      await loadBooks();
      toast(message);
      resolve();
    }, { once: true });
    requestClose();
  });
}

// ---- 保存・削除 ----
let busy = false;
async function submitEdit(run) {
  if (busy) return;
  busy = true;
  $('save').disabled = $('save-next').disabled = $('delete').disabled = true;
  showEditError('');
  try {
    await run();
  } catch (err) {
    showEditError(err.message);
  } finally {
    busy = false;
    $('save').disabled = $('save-next').disabled = $('delete').disabled = false;
  }
}

editForm.addEventListener('submit', e => {
  e.preventDefault();
  if (!isMine()) return;
  submitEdit(async () => {
    const adding = isNew();
    const saved = await saveBook();
    listStale = false;
    await closeAfterChange(`「${saved.book.title}」を${adding ? '登録' : '保存'}しました`);
  });
});

async function saveBook() {
  const body = formData();
  const saved = await api('save', { body });
  const shelf = body.copies.find(c => c.status === 'owned')?.shelf_id;
  if (isNew() && shelf) localStorage.setItem(lastShelfKey(), shelf);
  return saved;
}

$('save-next').addEventListener('click', () => {
  if (!isNew()) return;
  submitEdit(async () => {
    const saved = await saveBook();
    listStale = true;
    fillForm(blankBook());
    $('new-result').replaceChildren(el('p', { textContent: `「${saved.book.title}」を登録しました。次の本を探してください。` }));
    $('edit-body').scrollTop = 0;
    if (scanning) scanBook();
    else focusWord();
  });
});

$('delete').addEventListener('click', () => {
  const { id, title } = editing.book;
  if (!confirm(`「${title}」を削除します。所有・読書記録・レビューも消え、元に戻せません。よろしいですか？`)) return;
  submitEdit(async () => {
    await api('delete', { body: { id } });
    selected.delete(id);
    await closeAfterChange(`「${title}」を削除しました`);
  });
});

$('add-copy').addEventListener('click', () => $('copies').append(copyRow()));
$('add-log').addEventListener('click', () => {
  const row = logRow();
  $('logs').append(row);
  row.querySelector('.log-end').focus();
});

// ---- Amazon ----
function amazonUrl(withTag) {
  const isbn = field('isbn13').value.normalize('NFKC').replace(/[^0-9Xx]/g, '').toUpperCase();
  const tag = withTag ? meta.amazon_tag : '';
  let code = '';
  if (/^\d{9}[\dX]$/.test(isbn)) code = isbn;
  else if (/^978\d{10}$/.test(isbn)) {
    // ISBN-13 → ISBN-10（紙の本のAmazon商品番号と同じ）
    const core = isbn.slice(3, 12);
    const r = (11 - [...core].reduce((s, d, i) => s + d * (10 - i), 0) % 11) % 11;
    code = core + (r === 10 ? 'X' : r);
  } else if (/^979\d{10}$/.test(isbn)) {
    // 979で始まる本は10桁のISBNがないので検索結果を開く
    return `https://www.amazon.co.jp/s?k=${isbn}&i=stripbooks` + (tag ? `&tag=${tag}` : '');
  } else if (!isbn && /^[0-9A-Z]{10}$/.test(editing.book.asin || '')) code = editing.book.asin;
  return code && `https://www.amazon.co.jp/dp/${code}` + (tag ? `?tag=${tag}` : '');
}

function updateAmazon() {
  $('finder').hidden = field('isbn13').value.trim() !== '';
  const url = amazonUrl(false);
  $('amazon-open').hidden = !url;
  if (url) $('amazon-open').href = url;
  $('amazon-copy').hidden = !url || !meta.amazon_tag;
}
field('isbn13').addEventListener('input', updateAmazon);

$('amazon-copy').addEventListener('click', async () => {
  const url = amazonUrl(true);
  const button = $('amazon-copy');
  try {
    await navigator.clipboard.writeText(url);
    button.textContent = 'コピーしました';
    setTimeout(() => { button.textContent = 'アソシエイトリンクをコピー'; }, 2000);
  } catch {
    prompt('自動でコピーできませんでした。このリンクをコピーしてください', url);
  }
});

// ---- NDL（国立国会図書館）への問い合わせ ----
// NDLはまれに無応答やアクセス制限になるので、経過を表示しながら自動で数回試す。途中でキャンセルできる。
const NDL_ATTEMPTS = 3;
let ndlJob = null;

const sleep = (ms, signal) => new Promise((resolve, reject) => {
  const t = setTimeout(resolve, ms);
  signal.addEventListener('abort', () => { clearTimeout(t); reject(new DOMException('', 'AbortError')); }, { once: true });
});

/** 結果を返す。キャンセルされたら null */
async function askNdl(action, params, box) {
  ndlJob?.abort();
  const job = ndlJob = new AbortController();
  const { signal } = job;
  const text = el('span'), seconds = el('span', { ariaHidden: 'true' });
  const cancel = el('button', { type: 'button', textContent: 'キャンセル' });
  cancel.addEventListener('click', () => job.abort());
  box.replaceChildren(el('div', { className: 'row progress' }, el('span', {}, text, seconds), cancel));
  $('ndl').disabled = $('find').disabled = $('new-find').disabled = true;

  let timer;
  const show = (message, tick) => {
    clearInterval(timer);
    const start = Date.now();
    const update = () => { seconds.textContent = tick(Math.floor((Date.now() - start) / 1000)); };
    text.textContent = message;
    update();
    timer = setInterval(update, 500);
  };
  try {
    for (let i = 1; ; i++) {
      show(i === 1 ? (params.quick ? '本の情報を調べています…' : '国立国会図書館に問い合わせています…') : `もう一度問い合わせています…（${i}/${NDL_ATTEMPTS}回目）`, s => ` ${s}秒`);
      try {
        return await api(action, { params, signal });
      } catch (e) {
        if (signal.aborted || !e.ndl) throw e;
        if (i === NDL_ATTEMPTS || e.ndl === 'error') {
          throw new Error((e.ndl === 'busy' ? '国立国会図書館が混み合っています。' : '国立国会図書館から応答がありませんでした。')
            + '1分ほど待ってから、もう一度ボタンを押してください。入力した内容は、このまま保存できます。');
        }
        if (e.ndl === 'busy') {
          const wait = Math.min(Math.max(e.retryAfter || 0, 10 * i), 60);
          show('国立国会図書館が混み合っています。', s => `${Math.max(wait - s, 0)}秒後にもう一度試します`);
          await sleep(wait * 1000, signal);
        }
      }
    }
  } catch (e) {
    if (!signal.aborted) throw e;
    if (ndlJob === job) box.replaceChildren(el('p', { textContent: 'キャンセルしました。' }));
    return null;
  } finally {
    clearInterval(timer);
    if (ndlJob === job) {
      ndlJob = null;
      $('ndl').disabled = $('find').disabled = $('new-find').disabled = false;
    }
  }
}

const LABELS = { title: 'タイトル', series_name: 'シリーズ', series_no: '巻', author: '著者', publisher: '出版社', published_year: '出版年', pages: 'ページ数', series: 'レーベル', format: '形態', genre_id: 'ジャンル' };
const displayValue = (k, v) => k === 'format' ? meta.formats[v]
  : k === 'genre_id' ? meta.genres.find(g => g.id == v)?.name : v;

const familyNote = r => r.family.length ? el('small', { textContent: `${r.family.join('、')}の本棚にあります` }) : null;

$('ndl').addEventListener('click', fetchFromNdl);
async function fetchFromNdl() {
  const box = $('ndl-result'), target = editing;
  try {
    const r = await askNdl('ndl', { isbn: field('isbn13').value }, box);
    if (!r || editing !== target) return;
    const filled = [], differs = [];
    for (const [k, v] of Object.entries(r.fields)) {
      if (v === null || v === '') continue;
      if (field(k).value.trim() === '') { field(k).value = v; filled.push(LABELS[k]); }
      else if (field(k).value.trim() !== String(v)) differs.push([k, v]);
    }
    box.replaceChildren(el('p', { textContent: filled.length ? `空欄を埋めました: ${filled.join('、')}` : '空欄だった項目はありません。' }));
    if (differs.length) showDiffers(box, differs);
    if (r.source === 'openbd') {
      box.append(el('p', { className: 'note', textContent: '国立国会図書館から取得できなかったため、openBDの情報を使いました。項目が少なく、著者は1人だけのことがあります。' }));
    }
  } catch (e) {
    if (editing === target) box.replaceChildren(el('p', { className: 'error', textContent: e.message }));
  }
}

/** 入力済みの内容と違う項目を並べ、1つずつ、またはまとめて置き換えられるようにする */
function showDiffers(box, differs) {
  const all = el('button', { type: 'button', textContent: 'すべて置き換える' });
  const head = el('div', { className: 'row' }, el('span', { textContent: '入力済みの内容と違う項目:' }), all);
  const done = el('p', { textContent: '置き換えました。「保存する」を押すと確定します。', hidden: true });
  const rows = differs.map(([k, v]) => {
    const use = el('button', { type: 'button', textContent: '置き換える' });
    use.setAttribute('aria-label', `${LABELS[k]}を置き換える`);
    const row = el('div', { className: 'row' }, el('span', { textContent: `${LABELS[k]}: ${displayValue(k, v)}` }), use);
    use.addEventListener('click', () => {
      field(k).value = v;
      row.remove();
      const left = rows.filter(r => r.isConnected).length;
      all.hidden = left < 2;
      if (!left) { head.remove(); done.hidden = false; }
    });
    return row;
  });
  all.hidden = rows.length < 2;
  all.addEventListener('click', () => rows.filter(r => r.isConnected).forEach(r => r.querySelector('button').click()));
  box.append(head, ...rows, done);
}

// ---- タイトルから紙の本のISBN候補を探す ----
async function findCandidates() {
  const box = $('finder-result'), target = editing;
  try {
    const r = await askNdl('candidates', { word: $('finder-word').value, title: editing.book.title, author: field('author').value, series: field('series').value }, box);
    if (!r || editing !== target) return;
    const { candidates } = r;
    box.replaceChildren(...(candidates.length ? candidates.map(c => candidateRow(c, useIsbn))
      : [el('p', { textContent: '見つかりませんでした。言葉を短くするか、「Amazonで開く」から紙の本のISBNを調べてください。' })]));
  } catch (e) {
    if (editing === target) box.replaceChildren(el('p', { className: 'error', textContent: e.message }));
  }
}

function useIsbn(isbn) {
  field('isbn13').value = isbn;
  updateAmazon();
  fetchFromNdl();
}

function candidateRow(c, choose) {
  const kind = c.series || meta.formats[c.format] || '';
  const detail = [c.author, c.publisher, c.year, kind, c.size_cm && `${c.size_cm}cm`].filter(Boolean).join(' / ');
  const use = el('button', { type: 'button', textContent: 'この本にする' });
  use.hidden = !!c.registered;
  use.addEventListener('click', () => choose(c.isbn13));
  return el('div', { className: 'row candidate' }, el('span', {},
    el('strong', { textContent: c.title }), el('small', { textContent: detail }), el('small', { textContent: `ISBN ${c.isbn13}` }),
    c.registered ? el('small', { className: 'error', textContent: `登録済み: ${c.registered}` }) : null, familyNote(c)), use);
}
$('find').addEventListener('click', findCandidates);
$('finder-word').addEventListener('keydown', e => {
  if (e.key !== 'Enter' || e.isComposing) return;
  e.preventDefault();   // 保存ではなく検索を実行する
  if (!$('find').disabled) findCandidates();
});

// ---- 新しい本を探す（ISBNなら書誌をそのまま入れ、タイトルなら候補から選ぶ） ----
async function findNew() {
  const word = $('new-word').value.normalize('NFKC').trim();
  const box = $('new-result'), target = editing;
  if (!word) { $('new-word').focus(); return; }
  if (/^[\d\s‐-―-]{9,}[\dXx]$/.test(word)) { fillFromIsbn(word); return; }
  try {
    const r = await askNdl('candidates', { word, title: word, author: $('new-author').value }, box);
    if (!r || editing !== target) return;
    box.replaceChildren(...(r.candidates.length ? r.candidates.map(c => candidateRow(c, fillFromIsbn))
      : [el('p', { textContent: '見つかりませんでした。言葉を短くするか、本の裏表紙などにあるISBNで探してください。' })]));
  } catch (e) {
    if (editing === target) box.replaceChildren(el('p', { className: 'error', textContent: e.message }));
  }
}

function scanBook() {
  const target = editing;
  scanning = true;
  camera.open(isbn => {
    if (editing !== target) return;
    $('new-word').value = isbn;
    $('new-author').value = '';
    fillFromIsbn(isbn);
  });
}
$('scan').addEventListener('click', scanBook);

async function fillFromIsbn(isbn) {
  const box = $('new-result'), target = editing;
  try {
    const r = await askNdl('ndl', { isbn, quick: 1 }, box);
    if (!r || editing !== target) return;
    if (r.registered) {
      box.replaceChildren(el('p', { className: 'error', textContent: `この本は登録済みです: ${r.registered}` }));
      return;
    }
    // 前に選んだ本の情報が残らないよう、空の項目も含めて入れ直す
    for (const k of Object.keys(LABELS)) field(k).value = r.fields[k] ?? '';
    field('isbn13').value = r.isbn13;
    $('ndl-result').replaceChildren();
    updateAmazon();
    const f = r.fields;
    box.replaceChildren(el('div', { className: 'candidate chosen' }, el('span', {},
      el('strong', { textContent: f.title }),
      el('small', { textContent: [seriesText(f), f.author, f.publisher, f.published_year, f.series || meta.formats[f.format]].filter(Boolean).join(' / ') }),
      familyNote(r))),
      r.source === 'openbd' ? el('p', { className: 'note', textContent: '空欄のページ数やジャンルなどは、登録したあと夜中に国立国会図書館の情報で自動的に補います。' }) : '');
  } catch (e) {
    if (editing === target) box.replaceChildren(el('p', { className: 'error', textContent: e.message }));
  }
}

$('new-find').addEventListener('click', () => { scanning = false; findNew(); });
for (const id of ['new-word', 'new-author']) $(id).addEventListener('keydown', e => {
  if (e.key !== 'Enter' || e.isComposing) return;
  e.preventDefault();   // 登録ではなく検索を実行する
  if (!$('new-find').disabled) { scanning = false; findNew(); }
});
