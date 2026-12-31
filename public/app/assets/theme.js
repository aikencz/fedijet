/* Apply the saved theme before first paint to avoid a flash. */
(function () {
  try {
    var t = localStorage.getItem('fedijet-theme');
    if (t === 'light' || t === 'dark') document.documentElement.dataset.theme = t;
  } catch (e) {}
})();
