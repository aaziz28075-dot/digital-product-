(function () {
  function bulkUpd() {
    var c = document.querySelectorAll('.bulk-check:checked').length;
    var cnt = document.getElementById('bulkSelCount');
    var btn = document.getElementById('bulkRemoveBtn');
    var all = document.getElementById('bulkAll');
    if (cnt) cnt.textContent = c + ' selected';
    if (btn) btn.disabled = !c;
    if (all) {
      var t = document.querySelectorAll('.bulk-check').length;
      all.checked = t > 0 && c === t;
    }
  }
  document.querySelectorAll('.bulk-check').forEach(function (x) {
    x.addEventListener('change', bulkUpd);
  });
  var ba = document.getElementById('bulkAll');
  if (ba) {
    ba.addEventListener('change', function () {
      document.querySelectorAll('.bulk-check').forEach(function (x) { x.checked = ba.checked; });
      bulkUpd();
    });
  }
  var bf = document.getElementById('bulkRemoveForm');
  if (bf) {
    bf.addEventListener('submit', function (ev) {
      var c = document.querySelectorAll('.bulk-check:checked').length;
      if (!c) { ev.preventDefault(); return; }
      // collect selected ids into the (separate) bulk form before submitting
      bf.querySelectorAll('input[name="order_ids[]"]').forEach(function (n) { n.remove(); });
      document.querySelectorAll('.bulk-check:checked').forEach(function (x) {
        var inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = 'order_ids[]'; inp.value = x.value;
        bf.appendChild(inp);
      });
      if (!window.confirm('Archive ' + c + ' selected order(s)? Paid orders will be kept. Archived orders move to the Archived list. Continue?')) {
        ev.preventDefault();
      }
    });
  }
  document.querySelectorAll('.confirm-remove').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      if (!window.confirm(f.getAttribute('data-msg') || 'Archive this order?')) {
        ev.preventDefault();
      }
    });
  });
  bulkUpd();
})();
