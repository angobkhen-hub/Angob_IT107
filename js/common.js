let csrfToken = null;
async function api(url, body, retried) {
  const opt = {};
  if (body) {
    if (!csrfToken) { try { csrfToken = (await (await fetch('php/csrf.php')).json()).token; } catch {} }
    opt.method = 'POST';
    opt.headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken || '' };
    opt.body = JSON.stringify(body);
  }
  let data = {};
  try { const r = await fetch(url, opt); data = await r.json(); data.status = r.status; }
  catch { data = { success: false, error: 'Cannot reach the server.' }; }
  if (data.status === 403 && data.error === 'csrf' && !retried) { csrfToken = null; return api(url, body, true); }
  return data;
}
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

document.querySelectorAll('.toggle-pw').forEach(btn => {
  btn.addEventListener('click', () => {
    const input = document.getElementById(btn.getAttribute('aria-controls'));
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.textContent = show ? 'Hide' : 'Show';
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });
});
//ikk