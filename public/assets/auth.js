'use strict';
// ログイン、ログアウト、パスワードの変更
{
  const byId = id => document.getElementById(id);
  let waiting = null;
  let name = null;

  const showError = (form, message) => {
    const p = form.querySelector('.error');
    p.textContent = message;
    p.hidden = !message;
  };

  const submitTo = (form, send) => form.addEventListener('submit', async event => {
    event.preventDefault();
    const button = form.querySelector('[type=submit]');
    button.disabled = true;
    showError(form, '');
    try {
      await send(form.elements);
    } catch (e) {
      showError(form, e.message);
    } finally {
      button.disabled = false;
    }
  });

  // ログインが済んだら解決する。同時に何度呼ばれても画面は1つだけ出す
  window.askLogin = () => waiting ??= new Promise(resolve => {
    const dialog = byId('login');
    dialog.addEventListener('close', () => { waiting = null; resolve(); showName(); }, { once: true });
    dialog.showModal();
  });

  // ログインせずに閉じられないようにする（Escの連打でも閉じない）
  byId('login').addEventListener('keydown', e => { if (e.key === 'Escape') e.preventDefault(); });
  byId('login').addEventListener('cancel', e => e.preventDefault());

  submitTo(byId('login-form'), async fields => {
    await api('login', { body: { username: fields.username.value, password: fields.password.value } });
    fields.password.value = '';
    byId('login').close();
  });

  async function showName() {
    const { username } = await api('me');
    if (name !== null && name !== username) location.reload();   // 別の人がログインし直した
    name = username;
    byId('account-name').textContent = username;
    byId('password-form').elements.username.value = username;
  }

  byId('logout').addEventListener('click', async () => {
    await api('logout', { body: {} }).catch(() => null);
    location.reload();
  });

  byId('password-open').addEventListener('click', () => {
    byId('account').open = false;
    byId('password-form').reset();
    showError(byId('password-form'), '');
    byId('password').showModal();
  });
  byId('password-close').addEventListener('click', () => byId('password').close());

  submitTo(byId('password-form'), async fields => {
    if (fields.new.value !== fields.confirm.value) throw new Error('新しいパスワードと確認の入力が一致しません');
    await api('password', { body: { current: fields.current.value, new: fields.new.value } });
    byId('password').close();
    byId('password-form').reset();
    toast('パスワードを変更しました');
  });

  document.addEventListener('click', e => { if (!byId('account').contains(e.target)) byId('account').open = false; });
  document.addEventListener('DOMContentLoaded', () => showName().catch(() => null));
}
