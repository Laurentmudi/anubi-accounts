let rowN = 100;
function fmtN(n){return n.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});}
document.addEventListener('click', e => {
  const c = e.target.closest('[data-confirm]'); if (c && !confirm(c.dataset.confirm)) { e.preventDefault(); return; }
  if (e.target.closest('[data-nav]')) document.body.classList.toggle('nav-open');
  const a = e.target.closest('[data-addrow]');
  if (a) { const tb = document.querySelector(a.dataset.addrow); tb.insertAdjacentHTML('beforeend', document.getElementById(a.dataset.tpl).innerHTML.replaceAll('__i__', rowN++)); tb.dispatchEvent(new Event('change', {bubbles:true})); }
  const r = e.target.closest('.rm');
  if (r) { e.preventDefault(); const tb = r.closest('tbody'); if (tb.children.length > 1) { r.closest('tr').remove(); tb.dispatchEvent(new Event('change', {bubbles:true})); } }
});
document.addEventListener('DOMContentLoaded', () => {
  const f = document.getElementById('entryForm'); if (!f) return;
  const mode = () => f.querySelector('[name=type]:checked').value;
  function totals() {
    let d = 0, c = 0, m = mode();
    f.querySelectorAll('#lines tr').forEach(tr => { d += parseFloat(tr.querySelector('.dr').value) || 0; c += parseFloat(tr.querySelector('.cr').value) || 0; });
    const el = document.getElementById('tot'), diff = Math.round((d - c) * 100) / 100;
    if (m === 'JV') el.innerHTML = 'Debit ' + fmtN(d) + ' &nbsp; Credit ' + fmtN(c) + ' &nbsp; ' + (diff === 0 && d > 0 ? '<span class="ok">Balanced</span>' : '<span class="bad">Out by ' + fmtN(Math.abs(diff)) + '</span>');
    else el.textContent = 'Total ' + fmtN(m === 'RV' ? c : d);
  }
  function sync() {
    const m = mode();
    f.classList.remove('m-jv', 'm-rv', 'm-pv'); f.classList.add('m-' + m.toLowerCase());
    f.querySelectorAll('.cashbox').forEach(x => x.hidden = m === 'JV');
    document.getElementById('partyLbl').textContent = m === 'RV' ? 'Received from' : m === 'PV' ? 'Paid to' : 'Party (optional)';
    document.getElementById('cashLbl').textContent = m === 'RV' ? 'Money received into' : 'Money paid from';
    document.getElementById('lineHint').textContent = m === 'RV' ? 'What was the money for? Add one line per income account.' : m === 'PV' ? 'What was the money spent on? Add one line per expense account.' : 'Debits must equal credits.';
    totals();
  }
  function cur() {
    const o = f.querySelector('[name=currency]').selectedOptions[0], base = f.dataset.base;
    f.querySelector('.ratebox').hidden = o.value === base;
    if (o.value === base) f.querySelector('[name=rate]').value = 1;
  }
  f.querySelector('[name=currency]').addEventListener('change', e => { const o = e.target.selectedOptions[0]; if (o.value !== f.dataset.base) f.querySelector('[name=rate]').value = o.dataset.rate; cur(); });
  f.querySelectorAll('[name=type]').forEach(r => r.addEventListener('change', sync));
  f.addEventListener('input', totals); document.getElementById('lines').addEventListener('change', totals);
  sync(); cur();
});
