/**
 * PLEZZY coming soon page: Shop Now button and the strict 21+ check
 * (Confirm -> enter the shop, Cancel -> blocked, until Go back asks again).
 *
 * Loaded as a plain script right after the page markup, so Shop Now works at once
 * instead of waiting for the shop bundle.
 */
(function () {
const AGE_VERIFIED_KEY = "plezzy_age_verified_21";
const AGE_DENIED_KEY = "plezzy_age_denied_21";
const EXIT_REDIRECT_URL = "https://www.google.com";

// The store is looked up by name inside the try: merely touching it throws when cookies are blocked
function readStorage(store, key) {
  try {
    return window[store].getItem(key);
  } catch (e) {
    return null;
  }
}

function writeStorage(store, key, val) {
  try {
    window[store].setItem(key, val);
  } catch (e) {}
}

function removeStorage(store, key) {
  try {
    window[store].removeItem(key);
  } catch (e) {}
}

function isAgeDenied() {
  return (
    readStorage("sessionStorage", AGE_DENIED_KEY) === "true" ||
    readStorage("localStorage", AGE_DENIED_KEY) === "true"
  );
}

function isAgeVerified() {
  return !isAgeDenied() && readStorage("sessionStorage", AGE_VERIFIED_KEY) === "true";
}

  const root = document.getElementById("plezzy-jelly-landing");
  if (!root) return;
  root.dataset.ageGate = "closed";

  const params = new URLSearchParams(window.location.search || "");
  const revealEl = document.getElementById("plezzy-reveal");
  const revealGlow = document.getElementById("plezzy-reveal-glow");
  const shopBtn = document.getElementById("plezzy-reveal-shop-btn");
  const ageModal = document.getElementById("plezzy-age-modal");
  const ageConfirmBtn = document.getElementById("plezzy-age-confirm");
  const ageCancelBtn = document.getElementById("plezzy-age-cancel");
  const ageBackBtn = document.getElementById("plezzy-age-back");
  const ageLeaveBtn = document.getElementById("plezzy-age-leave");
  const ageDeniedEl = document.getElementById("plezzy-age-denied");

  let modalOpen = false;
  let enteredSite = false;
  let deniedActive = false;

  function unlockScroll() {
    document.documentElement.style.overflow = "";
    document.body.style.overflow = "";
  }

  function useStoreTitle() {
    if (document.title && document.title.toLowerCase().includes("coming soon")) {
      document.title = "PLEZZY";
    }
  }

  function setOpen(el, open) {
    if (!el) return;
    el.classList.toggle("is-open", open);
    el.setAttribute("aria-hidden", open ? "false" : "true");
  }

  function hideStore() {
    const appRoot = document.getElementById("root");
    if (!appRoot) return;
    appRoot.style.setProperty("display", "none", "important");
    appRoot.setAttribute("aria-hidden", "true");
  }

  function showDeniedScreen() {
    deniedActive = true;
    modalOpen = false;
    root.dataset.ageGate = "denied";
    root.classList.remove("modal-open", "is-exiting");
    root.classList.add("is-denied");
    root.style.display = "flex";
    root.style.opacity = "1";
    root.style.transform = "none";
    root.style.pointerEvents = "auto";

    hideStore();
    // The shop's own element comes later in the page than this script
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", hideStore);
    document.documentElement.style.overflow = "hidden";
    document.body.style.overflow = "hidden";

    if (revealEl) revealEl.style.display = "none";
    if (revealGlow) revealGlow.style.display = "none";
    setOpen(ageModal, false);
    setOpen(ageDeniedEl, true);
    document.title = "Access Restricted — 21+ Only";

    setTimeout(() => {
      if (ageBackBtn) ageBackBtn.focus();
    }, 120);
  }

  // Go back lifts the block only: the page reloads and the 21+ question is still asked
  if (ageBackBtn) {
    ageBackBtn.addEventListener("click", () => {
      removeStorage("sessionStorage", AGE_DENIED_KEY);
      removeStorage("localStorage", AGE_DENIED_KEY);
      removeStorage("sessionStorage", AGE_VERIFIED_KEY);
      const url = new URL(window.location.href);
      url.searchParams.delete("view");
      if (url.href === window.location.href) window.location.reload();
      else window.location.replace(url.href);
    });
  }
  if (ageLeaveBtn) {
    ageLeaveBtn.addEventListener("click", () => window.location.replace(EXIT_REDIRECT_URL));
  }

  // Strictly block anyone who previously cancelled 21+ verification (even via ?view=store or Back button)
  if (isAgeDenied()) {
    showDeniedScreen();
    return;
  }

  // Guard bfcache restores on Safari/Chrome Back button
  window.addEventListener("pageshow", () => {
    if (isAgeDenied()) showDeniedScreen();
  });

  // Direct store bypass (?view=store) OR already verified during this browser session
  if (params.get("view") === "store" || isAgeVerified()) {
    root.style.display = "none";
    unlockScroll();
    useStoreTitle();
    return;
  }

  // Lock page scroll while the coming soon page is up
  document.documentElement.style.setProperty("overflow", "hidden", "important");
  document.body.style.setProperty("overflow", "hidden", "important");

  function enterWebsite() {
    if (enteredSite || deniedActive) return;
    enteredSite = true;
    modalOpen = false;

    writeStorage("sessionStorage", AGE_VERIFIED_KEY, "true");
    removeStorage("sessionStorage", AGE_DENIED_KEY);
    removeStorage("localStorage", AGE_DENIED_KEY);

    setOpen(ageModal, false);
    root.dataset.ageGate = "verified";
    root.classList.remove("modal-open");
    root.classList.add("is-exiting");
    root.style.pointerEvents = "none";
    unlockScroll();
    useStoreTitle();

    root.style.transition = "opacity 0.5s ease";
    root.style.opacity = "0";
    setTimeout(() => { root.style.display = "none"; }, 520);
  }

  function openAgeModal() {
    if (enteredSite || deniedActive || !ageModal) return;
    modalOpen = true;
    root.dataset.ageGate = "open";
    root.classList.add("modal-open");
    setOpen(ageModal, true);
    setTimeout(() => {
      if (ageConfirmBtn && modalOpen) ageConfirmBtn.focus();
    }, 120);
  }

  function closeAgeModal() {
    if (deniedActive || enteredSite || !ageModal) return;
    modalOpen = false;
    root.dataset.ageGate = "closed";
    root.classList.remove("modal-open");
    setOpen(ageModal, false);
    if (shopBtn) shopBtn.focus();
  }

  function handleAgeCancel() {
    writeStorage("sessionStorage", AGE_DENIED_KEY, "true");
    writeStorage("localStorage", AGE_DENIED_KEY, "true");
    removeStorage("sessionStorage", AGE_VERIFIED_KEY);
    showDeniedScreen();
  }

  if (shopBtn) shopBtn.addEventListener("click", openAgeModal);
  if (ageConfirmBtn) ageConfirmBtn.addEventListener("click", enterWebsite);
  if (ageCancelBtn) ageCancelBtn.addEventListener("click", handleAgeCancel);
  if (ageModal) {
    ageModal.addEventListener("click", (e) => {
      if (e.target === ageModal) closeAgeModal();
    });
  }
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && modalOpen) closeAgeModal();
  });
})();
