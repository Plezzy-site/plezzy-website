/* Shop pages opened directly show the same jelly landing (and its 21+ pop-up) as the
   home page. The landing is read from "/", so index.html stays its only copy. */
(function () {
  function stored(store, key) {
    try { return window[store].getItem(key) === "true"; } catch (e) { return false; }
  }
  var denied = stored("sessionStorage", "plezzy_age_denied_21") || stored("localStorage", "plezzy_age_denied_21");
  if (!denied && stored("sessionStorage", "plezzy_age_verified_21")) return;

  // Plain pink cover until the jelly is ready, so the shop never flashes first
  var cover = document.createElement("style");
  cover.textContent = "html{overflow:hidden!important}html::before{content:'';position:fixed;inset:0;z-index:999998;background:linear-gradient(180deg,#fea4c0,#fed3e3 60%,#feeaf3)}";
  document.head.appendChild(cover);

  function load(tag, props) {
    return new Promise(function (resolve, reject) {
      var el = document.createElement(tag);
      for (var k in props) el[k] = props[k];
      el.onload = resolve;
      el.onerror = reject;
      document.head.appendChild(el);
    });
  }
  var ready = new Promise(function (resolve) {
    if (document.readyState !== "loading") resolve();
    else document.addEventListener("DOMContentLoaded", resolve);
  });

  Promise.all([fetch("/").then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); }), ready])
    .then(function (got) {
      var home = new DOMParser().parseFromString(got[0], "text/html");
      var url = function (selector, attr) { return home.querySelector(selector).getAttribute(attr); };
      var landing = document.importNode(home.getElementById("plezzy-jelly-landing"), true);
      return Promise.all([
        load("link", { rel: "stylesheet", href: url('link[href*="jelly-landing.css"]', "href") }),
        load("script", { src: url('script[src*="gsap"]', "src") }).catch(function () { })
      ]).then(function () {
        document.body.insertBefore(landing, document.body.firstChild);
        return import(url('script[src*="jelly-controller.js"]', "src"));
      });
    })
    .then(function () { cover.remove(); })
    .catch(function () { window.location.replace("/"); });
})();
