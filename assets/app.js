// 前台交互：分类筛选、关键词实时筛选、搜索引擎切换
(function () {
  var engineUrl = '';
  var engines = document.querySelectorAll('.engine');
  engines.forEach(function (btn) {
    if (btn.classList.contains('active')) engineUrl = btn.dataset.url;
    btn.addEventListener('click', function () {
      engines.forEach(function (b) { b.classList.remove('active'); });
      btn.classList.add('active');
      engineUrl = btn.dataset.url;
    });
  });

  var input = document.getElementById('search-input');
  var cards = Array.prototype.slice.call(document.querySelectorAll('.card'));
  var sections = Array.prototype.slice.call(document.querySelectorAll('.cat-section'));
  var emptyTip = document.getElementById('empty-tip');
  var currentCat = 'all';

  function applyFilter() {
    var kw = input.value.trim().toLowerCase();
    var visible = 0;
    sections.forEach(function (sec) {
      var catMatch = currentCat === 'all' || sec.dataset.cat === currentCat || kw !== '';
      var secVisible = 0;
      sec.querySelectorAll('.card').forEach(function (card) {
        var show = catMatch && (kw === '' || card.dataset.search.indexOf(kw) !== -1);
        card.style.display = show ? '' : 'none';
        if (show) { secVisible++; visible++; }
      });
      sec.style.display = secVisible ? '' : 'none';
    });
    emptyTip.hidden = visible !== 0;
  }

  input.addEventListener('input', applyFilter);

  document.getElementById('search-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var kw = input.value.trim();
    if (kw && engineUrl) window.open(engineUrl + encodeURIComponent(kw), '_blank');
  });

  document.querySelectorAll('.cat-nav a').forEach(function (a) {
    a.addEventListener('click', function (ev) {
      ev.preventDefault();
      document.querySelectorAll('.cat-nav a').forEach(function (x) { x.classList.remove('active'); });
      a.classList.add('active');
      currentCat = a.dataset.cat;
      applyFilter();
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
  });
})();

/* v1.4.0 深色模式 + 快捷键 */
(function () {
  var saved = localStorage.getItem('nav-dark');
  if (saved === '1' || (saved === null && matchMedia('(prefers-color-scheme: dark)').matches)) {
    document.documentElement.classList.add('dark');
  }
  var btn = document.getElementById('dark-toggle');
  if (btn) btn.addEventListener('click', function () {
    var on = document.documentElement.classList.toggle('dark');
    localStorage.setItem('nav-dark', on ? '1' : '0');
    btn.textContent = on ? '☀️' : '🌙';
  });
  document.addEventListener('keydown', function (e) {
    var input = document.getElementById('search-input');
    if (!input) return;
    if (e.key === '/' && document.activeElement !== input) { e.preventDefault(); input.focus(); }
    if (e.key === 'Escape' && document.activeElement === input) {
      input.value = ''; input.dispatchEvent(new Event('input')); input.blur();
    }
  });
})();
