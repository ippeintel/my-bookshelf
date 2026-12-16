'use strict';
const $ = id => document.getElementById(id);
const filters = $('filters');
const FILTER_KEYS = ['q', 'shelf', 'format', 'genre', 'status', 'sort'];

let meta = null;
let owner = '';   // 誰の本棚を見ているか。空なら自分
const PER_LOAD = 50;   // スクロールで1回に読み込む冊数
let result = { books: [], ids: [], total: 0 };
let loadingMore = false;
const selected = new Set();
let requestNo = 0;

async function api(action, { params = {}, body, signal } = {}) {
  const url = 'api.php?' + new URLSearchParams({ action, ...params });
  const res = await fetch(url, body ? {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'bookshelf' },
    body: JSON.stringify(body),
  } : { signal });
  const data = await res.json().catch(() => null);
  if (res.status === 401 && data?.login) {
    // 編集中に期限が切れても入力内容を残せるよう、その場でログインしてもらってから同じ操作をやり直す
    await askLogin();
    signal?.throwIfAborted();
    return api(action, { params, body, signal });
  }
  if (!res.ok || !data) {
    const error = new Error(data?.error || 'サーバーから正しい応答がありませんでした');
    throw Object.assign(error, { ndl: data?.ndl, retryAfter: data?.retry_after });
  }
  return data;
}

function el(tag, props = {}, ...children) {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children.filter(c => c !== null));
  return e;
}

function setOptions(select, options) {
  const current = select.value;
  select.replaceChildren(...options.map(([value, text]) => el('option', { value, textContent: text })));
  if (options.some(([value]) => String(value) === current)) select.value = current;
}

const pairs = {
  shelf: () => meta.shelves.map(s => [s.id, s.name]),
  format: () => Object.entries(meta.formats),
  genre: () => meta.genres.map(g => [g.id, g.name]),
  status: () => Object.entries(meta.statuses),
};

const isMine = () => meta.owner === meta.me;

async function loadMeta() {
  meta = await api('meta', { params: owner ? { owner } : {} });
  if (isMine()) owner = '';
  setOptions($('owner'), meta.users.map(u => [u.id, u.id === meta.me ? '自分の本棚' : `${u.name}の本棚`]));
  $('owner').value = meta.owner;
  $('owner').hidden = meta.users.length < 2;
  $('viewing').textContent = `${meta.users.find(u => u.id === meta.owner).name}の本棚を見ています（閲覧のみ）`;
  $('viewing').hidden = isMine();
  document.body.classList.toggle('view-only', !isMine());
  $('grand-total').textContent = `${meta.total}冊`;
  setOptions(filters.shelf, [['', '本棚: すべて'], ...meta.shelves.map(s => [s.id, `${s.name} (${s.n})`]), ['none', '所有なし']]);
  setOptions(filters.format, [['', '形態: すべて'], ...pairs.format(), ['none', '未設定']]);
  setOptions(filters.genre, [['', 'ジャンル: すべて'], ...pairs.genre(), ['none', '未設定']]);
  setOptions(filters.status, [['', '読書状況: すべて'], ...pairs.status()]);
  $('todo-label').querySelector('span').textContent = `紙の本のISBN待ちだけ表示 (${meta.isbn_todo}冊)`;
  $('todo-label').hidden = !meta.isbn_todo && !filters.todo.checked;
  renderBulkValues();
}

function renderBulkValues() {
  setOptions($('bulk-value'), [['', '選んでください'], ...pairs[$('bulk-field').value]()]);
}

function currentFilters() {
  const f = Object.fromEntries(FILTER_KEYS.map(k => [k, filters[k].value.trim()]).filter(([, v]) => v !== ''));
  if (filters.todo.checked) f.todo = 'isbn';
  if (owner) f.owner = owner;
  return f;
}

/**
 * 一覧を読み直す。編集のあとなどにスクロール位置を保てるよう、読み込み済みの冊数はそのまま読み直す。
 * 条件を変えたときは reset で先頭の分だけにする
 */
async function loadBooks({ reset = false } = {}) {
  const no = ++requestNo;
  loadingMore = false;
  const limit = reset ? PER_LOAD : Math.max(PER_LOAD, result.books.length);
  try {
    const data = await api('books', { params: { ...currentFilters(), offset: 0, limit } });
    if (no !== requestNo) return;   // 入力中に古い応答が後から届いても無視する
    result = data;
    const qs = new URLSearchParams(currentFilters()).toString();
    history.replaceState(history.state, '', qs ? '?' + qs : location.pathname);
    showMessage(data.total ? '' : '条件に合う本はありません。');
  } catch (e) {
    if (no !== requestNo) return;
    result = { books: [], ids: [], total: 0 };
    showMessage(e.message);
  }
  render();
}

/** 続きを読み込んで一覧の後ろに足す */
async function loadMore() {
  if (loadingMore || result.books.length >= result.total) return;
  loadingMore = true;
  const no = requestNo;
  $('more-button').disabled = true;
  $('more-button').textContent = '読み込み中…';
  try {
    const data = await api('books', { params: { ...currentFilters(), offset: result.books.length, limit: PER_LOAD } });
    if (no !== requestNo) return;   // 読み込み中に条件が変わった
    const have = new Set(result.books.map(b => b.id));
    const added = data.books.filter(b => !have.has(b.id));
    result = { ...data, books: [...result.books, ...added] };
    $('list').append(...added.map(bookRow));
    renderMore();
    renderSelection();
  } catch (e) {
    if (no === requestNo) toast(`続きを読み込めませんでした: ${e.message}`);
  } finally {
    if (no === requestNo) {
      loadingMore = false;
      $('more-button').disabled = false;
      $('more-button').textContent = '続きを表示';
      // 画面が縦に長く、足した分でもまだ終わりが見えているときは、続けて読み込む
      if (moreVisible) loadMore();
    }
  }
}

// 一覧の終わりが近づいたら続きを読み込む。ボタンは、自動で読み込まれないときの予備
let moreVisible = false;
new IntersectionObserver(entries => {
  moreVisible = entries[0].isIntersecting;
  if (moreVisible) loadMore();
}, { rootMargin: '0px 0px 800px 0px' }).observe($('more'));
$('more-button').addEventListener('click', loadMore);

function renderMore() {
  $('more').hidden = result.books.length >= result.total;
}

function showMessage(text) {
  $('message').textContent = text;
  $('message').hidden = !text;
}

const seriesText = b => [b.series_name, b.series_no].filter(Boolean).join(' ');

function cover(b) {
  const box = el('span', { className: 'cover', textContent: b.title.slice(0, 18) });
  box.setAttribute('aria-hidden', 'true');
  box.style.setProperty('--hue', (b.id * 47) % 360);
  if (/^https:\/\//.test(b.cover_url || '')) {
    const img = el('img', { src: b.cover_url, alt: '', loading: 'lazy' });
    img.onerror = () => img.remove();
    box.append(img);
  }
  return box;
}

function bookRow(b) {
  const check = el('input', { type: 'checkbox', checked: selected.has(b.id) });
  check.dataset.id = b.id;
  check.setAttribute('aria-label', `「${b.title}」を選択`);
  const byline = [b.author, b.publisher, b.published_year].filter(Boolean).join(' / ');
  const badge = (text, cls = '') => el('span', { className: `badge ${cls}`, textContent: text });
  const open = el('button', { type: 'button', className: 'open' }, cover(b),
    el('span', { className: 'info' },
      el('span', { className: 'title', textContent: b.title }),
      seriesText(b) ? el('span', { className: 'series', textContent: seriesText(b) }) : '',
      el('span', { className: 'byline', textContent: byline }),
      el('span', { className: 'badges' },
        badge(b.shelves || (b.sold ? '売却済み' : '所有なし'), b.shelves && b.shelves !== '（未設定）' ? 'shelf' : 'muted'),
        badge(meta.statuses[b.reading_status], b.reading_status),
        badge(meta.formats[b.format] || '形態 未設定', b.format ? '' : 'muted'),
        badge(b.genre || 'ジャンル 未設定', b.genre ? '' : 'muted'))));
  open.addEventListener('click', () => openEdit(b.id));
  return el('li', {}, el('label', { className: 'check own' }, check), open);
}

function render() {
  $('list').replaceChildren(...result.books.map(bookRow));
  $('count').textContent = `${result.total}冊`;
  renderMore();
  renderSelection();
}

function renderSelection() {
  for (const c of $('list').querySelectorAll('input')) c.checked = selected.has(Number(c.dataset.id));
  const onPage = result.books.filter(b => selected.has(b.id)).length;
  $('check-page').checked = onPage > 0 && onPage === result.books.length;
  $('check-page').indeterminate = onPage > 0 && onPage < result.books.length;
  $('check-page').disabled = !result.books.length;
  $('bulk').hidden = !selected.size;
  $('selected-count').textContent = `${selected.size}冊を選択中`;
  $('select-all').textContent = `条件に合う${result.total}冊すべてを選択`;
  $('select-all').hidden = result.ids.every(id => selected.has(id));
}

/**
 * 閉じるボタン・Esc・スマホの「戻る」のどれでも閉じられるダイアログ。開くときに履歴を1つ積む。
 * canClose が false を返したら閉じない。閉じるときは必ず onClose を呼ぶ
 */
function backableDialog(dialog, { canClose = () => true, onClose = () => {} } = {}) {
  let closing = false;
  const shut = () => { dialog.close(); onClose(); };
  const close = () => { closing = true; shut(); history.back(); };
  const request = () => { if (dialog.open && canClose()) close(); };
  addEventListener('popstate', () => {
    if (closing) { closing = false; return; }
    if (!dialog.open) return;
    if (canClose()) shut();
    else history.pushState({ dialog: dialog.id }, '');
  });
  // Escの連打では cancel を止めてもブラウザが閉じてしまうため、キー入力の段階で受け取る
  dialog.addEventListener('keydown', e => {
    if (e.key !== 'Escape' || e.isComposing) return;
    e.preventDefault();
    if (!e.repeat) request();
  });
  dialog.addEventListener('cancel', e => { e.preventDefault(); request(); });
  return { open() { history.pushState({ dialog: dialog.id }, ''); dialog.showModal(); }, close, request };
}

let toastTimer;
function toast(text) {
  $('toast').textContent = text;
  $('toast').hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { $('toast').hidden = true; }, 5000);
}

// 条件を変えたら選択は解除する（画面に見えていない本を誤って変更しないため）
function filtersChanged() {
  selected.clear();
  loadBooks({ reset: true }).then(() => scrollTo(0, 0));
}

let typingTimer;
filters.q.addEventListener('input', () => {
  clearTimeout(typingTimer);
  typingTimer = setTimeout(filtersChanged, 300);
});
for (const s of [...filters.querySelectorAll('select'), filters.todo]) s.addEventListener('change', filtersChanged);
filters.addEventListener('submit', e => { e.preventDefault(); clearTimeout(typingTimer); filtersChanged(); });
$('clear').addEventListener('click', () => {
  for (const k of FILTER_KEYS) filters[k].value = '';
  filters.todo.checked = false;
  filtersChanged();
});

// バーコードで検索する。持っているかを確かめる用途なので、ほかの絞り込みは外して全体から探す
$('search-scan').addEventListener('click', () => camera.open(async isbn => {
  clearTimeout(typingTimer);
  for (const k of FILTER_KEYS) if (k !== 'sort') filters[k].value = '';
  filters.todo.checked = false;
  filters.q.value = isbn;
  selected.clear();
  const loading = loadBooks({ reset: true }), no = requestNo;
  await loading;
  if (no !== requestNo) return;   // 待つ間に別の条件で探し直した
  scrollTo(0, 0);
  if (!result.total && $('message').textContent === '条件に合う本はありません。') {   // 通信エラーの文は残す
    showMessage(`ISBN ${isbn} の本は、この本棚に登録されていません。`);
    // 自分の本棚なら、そのまま登録へ進めるようにする（家族の本棚は閲覧のみ）
    if (isMine()) $('message').append(el('br'),
      el('button', { type: 'button', className: 'primary', textContent: 'この本を登録', onclick: () => openNew(isbn) }));
  }
}));

$('list').addEventListener('change', e => {
  const id = Number(e.target.dataset.id);
  e.target.checked ? selected.add(id) : selected.delete(id);
  renderSelection();
});
$('check-page').addEventListener('change', e => {
  for (const b of result.books) e.target.checked ? selected.add(b.id) : selected.delete(b.id);
  renderSelection();
});
$('select-all').addEventListener('click', () => { result.ids.forEach(id => selected.add(id)); renderSelection(); });
$('deselect').addEventListener('click', () => { selected.clear(); renderSelection(); });
$('bulk-field').addEventListener('change', renderBulkValues);

// 見る本棚を切り替える。本棚の絞り込みは人ごとに違うので、条件はすべて外す
$('owner').addEventListener('change', async () => {
  const before = owner;
  owner = $('owner').value;
  try {
    for (const k of FILTER_KEYS) filters[k].value = '';
    filters.todo.checked = false;
    await loadMeta();
    filtersChanged();
  } catch (e) {
    owner = before;
    $('owner').value = meta.owner;
    toast(e.message);
  }
});

$('bulk').addEventListener('submit', async e => {
  e.preventDefault();
  const field = $('bulk-field'), value = $('bulk-value');
  if (!value.value) { toast('変更後の値を選んでください'); return; }
  const fieldName = field.selectedOptions[0].textContent, valueName = value.selectedOptions[0].textContent;
  if (selected.size > 10 && !confirm(`${selected.size}冊の${fieldName}を「${valueName}」に変更します。よろしいですか？`)) return;
  $('apply').disabled = true;
  try {
    const r = await api('bulk', { body: { ids: [...selected], field: field.value, value: value.value } });
    selected.clear();
    await loadMeta();
    await loadBooks();
    toast(`${r.updated}冊の${fieldName}を「${valueName}」に変更しました`
      + (r.skipped ? `（所有していない、または複数所有の${r.skipped}冊は対象外）` : ''));
  } catch (err) {
    toast(`変更できませんでした: ${err.message}`);
  } finally {
    $('apply').disabled = false;
  }
});

(async () => {
  const url = new URLSearchParams(location.search);
  owner = url.get('owner') || '';
  try {
    await loadMeta();
  } catch (e) {
    showMessage(e.message);
    return;
  }
  for (const k of FILTER_KEYS) if (url.has(k)) filters[k].value = url.get(k);
  if (url.get('todo') === 'isbn') { filters.todo.checked = true; $('todo-label').hidden = false; }
  loadBooks({ reset: true });
})();
