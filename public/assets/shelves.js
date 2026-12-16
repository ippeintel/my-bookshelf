'use strict';
// 本棚の追加・名前変更・並べ替え・削除。保存するまでは画面の中だけの変更
{
  const dialog = $('shelves'), list = $('shelf-list'), form = $('shelves-form');
  const UNSET = '（未設定）';
  let rows = [];        // { id, name, n, deleted, moveTo }
  let fixed = null;     // （未設定）の棚
  let saved = '';

  const payload = () => ({
    shelves: rows.filter(r => !r.deleted).map(r => ({ id: r.id, name: r.name.trim() })),
    deleted: rows.filter(r => r.deleted).map(r => ({ id: r.id, move_to: r.n ? r.moveTo : 0 })),
  });
  const dirty = () => JSON.stringify(payload()) !== saved;
  const pane = backableDialog(dialog, { canClose: () => !dirty() || confirm('保存していない変更があります。保存せずに閉じますか？') });
  const showError = text => { $('shelves-error').textContent = text; $('shelves-error').hidden = !text; };

  function button(text, label, onClick, disabled = false) {
    const b = el('button', { type: 'button', textContent: text, disabled });
    b.setAttribute('aria-label', label);
    b.addEventListener('click', onClick);
    return b;
  }

  function move(row, step) {
    // 削除の印が付いた行は飛ばして、見えている順で入れ替える
    const visible = rows.filter(r => !r.deleted);
    const other = visible[visible.indexOf(row) + step];
    const a = rows.indexOf(row), b = rows.indexOf(other);
    [rows[a], rows[b]] = [rows[b], rows[a]];
    render();
    const li = list.children[rows.indexOf(row)];
    (li.querySelector(step < 0 ? '.up:enabled' : '.down:enabled') ?? li.querySelector('button:enabled')).focus();
  }

  function activeRow(row, i, count) {
    const label = row.name || '新しい本棚';
    const name = el('input', { value: row.name, maxLength: 50, placeholder: '本棚の名前' });
    name.setAttribute('aria-label', '本棚の名前');
    name.addEventListener('input', () => { row.name = name.value; });
    const up = button('↑', `「${label}」を上へ`, () => move(row, -1), i === 0);
    const down = button('↓', `「${label}」を下へ`, () => move(row, 1), i === count - 1);
    up.className = 'up';
    down.className = 'down';
    return el('li', {}, up, down, name, el('span', { className: 'n', textContent: `${row.n}冊` }),
      button('削除', `「${label}」を削除`, () => {
        if (!row.id) rows.splice(rows.indexOf(row), 1);
        else Object.assign(row, { deleted: true, moveTo: fixed?.id ?? '' });
        render();
      }));
  }

  function deletedRow(row) {
    const undo = button('戻す', `「${row.name}」の削除をやめる`, () => { row.deleted = false; render(); });
    const text = el('span', { className: 'text', textContent: row.n ? `「${row.name}」を削除し、${row.n}冊を移す` : `「${row.name}」を削除` });
    if (!row.n) return el('li', { className: 'deleted' }, text, undo);
    const to = el('select');
    to.setAttribute('aria-label', `「${row.name}」の本の移動先`);
    const choices = [...rows.filter(r => r.id && !r.deleted), ...(fixed ? [fixed] : [])];
    setOptions(to, [['', '移動先を選ぶ'], ...choices.map(r => [r.id, r.name])]);
    if (!choices.some(r => r.id === row.moveTo)) row.moveTo = '';   // 移動先にしていた棚も削除された
    to.value = row.moveTo;
    to.addEventListener('change', () => { row.moveTo = Number(to.value) || ''; });
    return el('li', { className: 'deleted' }, text, to, undo);
  }

  function render() {
    const visible = rows.filter(r => !r.deleted);
    list.replaceChildren(
      ...rows.map(r => r.deleted ? deletedRow(r) : activeRow(r, visible.indexOf(r), visible.length)),
      ...(fixed ? [el('li', { className: 'fixed' }, el('span', { className: 'text', textContent: UNSET }), el('span', { className: 'n', textContent: `${fixed.n}冊` }))] : []));
  }

  $('shelves-open').addEventListener('click', async () => {
    $('account').open = false;
    try {
      const own = await api('meta');   // 家族の本棚を見ているときも、整理するのは自分の本棚
      rows = own.shelves.filter(s => s.name !== UNSET).map(s => ({ ...s, deleted: false, moveTo: '' }));
      fixed = own.shelves.find(s => s.name === UNSET) ?? null;
    } catch (e) {
      toast(e.message);
      return;
    }
    saved = JSON.stringify(payload());
    showError('');
    render();
    pane.open();
    list.scrollTop = 0;
  });

  $('shelf-add').addEventListener('click', () => {
    rows.push({ id: 0, name: '', n: 0, deleted: false, moveTo: '' });
    render();
    const input = list.children[rows.length - 1].querySelector('input');
    input.focus();
    input.scrollIntoView({ block: 'nearest' });
  });

  $('shelves-close').addEventListener('click', pane.request);
  addEventListener('beforeunload', e => { if (dialog.open && dirty()) e.preventDefault(); });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const body = payload();
    if (rows.some(r => r.deleted && r.n && !r.moveTo)) { showError('削除する本棚の本の、移動先を選んでください'); return; }
    $('shelves-save').disabled = true;
    showError('');
    try {
      await api('shelves', { body });
      saved = JSON.stringify(payload());
      pane.close();
      await loadMeta();
      await loadBooks();
      toast('本棚を保存しました');
    } catch (err) {
      if (dialog.open) showError(err.message);
      else toast(err.message);
    } finally {
      $('shelves-save').disabled = false;
    }
  });
}
