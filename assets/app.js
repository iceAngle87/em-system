// 单据明细行：加行 / 删行
function addRow(tableId) {
  var tbody = document.getElementById(tableId).getElementsByTagName('tbody')[0];
  var rows = tbody.rows;
  var last = rows[rows.length - 1];
  var clone = last.cloneNode(true);
  var inputs = clone.getElementsByTagName('input');
  for (var i = 0; i < inputs.length; i++) inputs[i].value = '';
  var selects = clone.getElementsByTagName('select');
  for (var j = 0; j < selects.length; j++) selects[j].selectedIndex = 0;
  var calc = clone.querySelectorAll('.calc-l,.calc-m,.calc-t');
  for (var k = 0; k < calc.length; k++) calc[k].textContent = '';
  var auto = clone.querySelectorAll('.auto-price');
  for (var n = 0; n < auto.length; n++) auto[n].textContent = '—';
  tbody.appendChild(clone);
}

function delRow(btn) {
  var tr = btn.closest('tr');
  var tbody = tr.parentNode;
  if (tbody.rows.length <= 1) {
    var inputs = tr.getElementsByTagName('input');
    for (var i = 0; i < inputs.length; i++) inputs[i].value = '';
    var selects = tr.getElementsByTagName('select');
    for (var j = 0; j < selects.length; j++) selects[j].selectedIndex = 0;
    return;
  }
  tbody.removeChild(tr);
}

// 库存单据：出库 / 调拨 / 退料选物料后，按发出仓结存均价自动带出单价（不可手填）
function fillAutoPrice(sel) {
  var tr = sel.closest('tr');
  var cell = tr ? tr.querySelector('.auto-price') : null;
  if (!cell) return;
  var map = window.WH_PRICES || {};
  var p = map[sel.value];
  cell.textContent = (p !== undefined && p !== '')
    ? Number(p).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    : '—';
}

document.addEventListener('change', function (e) {
  if (e.target && e.target.matches('#docLines select[name="material_id[]"]')) fillAutoPrice(e.target);
});

// 成本明细：数量 / 施工单价 / 材料单价变化时即时算出三个合价
function costRow(el) {
  var tr = el.closest('tr');
  var q = parseFloat(tr.querySelector('input[name="c_qty[]"]').value) || 0;
  var l = parseFloat(tr.querySelector('input[name="c_labor[]"]').value) || 0;
  var m = parseFloat(tr.querySelector('input[name="c_mat[]"]').value) || 0;
  var f = function (v) { return v ? v.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : ''; };
  tr.querySelector('.calc-l').textContent = f(q * l);
  tr.querySelector('.calc-m').textContent = f(q * m);
  tr.querySelector('.calc-t').textContent = f(q * (l + m));
}

// 调拨单：完工项目只能“调拨出库”（项目库 → 本级库），其余项目是“调拨入库”
function transferHint() {
  var note = document.getElementById('routeHint');
  if (!note) return;
  var sel = document.querySelector('form select[name="project_id"]');
  var tags = window.PROJECT_TAGS || {};
  var tag = sel && sel.value ? tags[sel.value] : '';
  if (tag === 'done') {
    note.textContent = '完工项目：只能调拨出库（项目库 → 公司本级库），不能再往项目库调入';
    note.style.color = '#b45309';
  } else {
    note.textContent = '待进场 / 已进场：本级库 → 项目库（进场备料）';
    note.style.color = '';
  }
}
document.addEventListener('DOMContentLoaded', function () {
  var sel = document.querySelector('form select[name="project_id"]');
  if (sel && document.getElementById('routeHint')) {
    sel.addEventListener('change', transferHint);
    transferHint();
  }
});
// 采购订单：按申请单快速带出明细（前端简化，仅提示）
document.addEventListener('DOMContentLoaded', function () {
  var prSel = document.querySelector('select[name=pr_id]');
  if (prSel) {
    prSel.addEventListener('change', function () {
      if (this.value) {
        var tip = document.createElement('div');
        tip.className = 'hint';
        tip.textContent = '提示：可从申请单复制物料与数量，单价按供应商报价填写。';
        var host = this.closest('.form-grid');
        if (host && !host.querySelector('.pr-tip')) {
          tip.classList.add('pr-tip');
          host.appendChild(tip);
        }
      }
    });
  }
});
