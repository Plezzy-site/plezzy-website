/**
 * PLEZZY Interactive Jelly Landing Controller
 * Coordinates: spoon cursor, Three.js 3D jelly scene, CSS fallback,
 * strict 4-click bite guard, GSAP brand reveal, Shop Now button,
 * and strict 21+ age verification gate (Confirm -> enter, Cancel -> block & exit).
 */
import { initPlezzyJellyScene } from "./jelly-scene.js?v=20261229_jelly_v11";
import { playJellyBiteSound, unlockJellyAudio } from "./jelly-audio.js?v=20261229_jelly_v3";

const AGE_VERIFIED_KEY = "plezzy_age_verified_21";
const AGE_DENIED_KEY = "plezzy_age_denied_21";
const EXIT_REDIRECT_URL = "https://www.google.com";

function readStorage(store, key) {
  try {
    return store.getItem(key);
  } catch (e) {
    return null;
  }
}

function writeStorage(store, key, val) {
  try {
    store.setItem(key, val);
  } catch (e) {}
}

function removeStorage(store, key) {
  try {
    store.removeItem(key);
  } catch (e) {}
}

function isAgeDenied() {
  return (
    readStorage(window.sessionStorage, AGE_DENIED_KEY) === "true" ||
    readStorage(window.localStorage, AGE_DENIED_KEY) === "true"
  );
}

function isAgeVerified() {
  return !isAgeDenied() && readStorage(window.sessionStorage, AGE_VERIFIED_KEY) === "true";
}

(function () {
  const root = document.getElementById("plezzy-jelly-landing");
  if (!root) return;
  root.dataset.bites = "0";
  root.dataset.ageGate = "closed";

  const pathname = (window.location.pathname || "").toLowerCase();
  const params = new URLSearchParams(window.location.search || "");
  const isAdminRoute =
    pathname.startsWith("/admin") ||
    params.has("admin") ||
    params.get("view") === "admin" ||
    window.location.hash === "#admin";

  // Always let the store owner access /admin cleanly
  if (isAdminRoute) {
    root.style.display = "none";
    document.documentElement.style.overflow = "";
    document.body.style.overflow = "";
    return;
  }

  const canvas = document.getElementById("plezzy-jelly-canvas");
  const spoonEl = document.getElementById("plezzy-spoon-cursor");
  const mobileSpoon = document.getElementById("plezzy-mobile-spoon");
  const revealEl = document.getElementById("plezzy-reveal");
  const revealGlow = document.getElementById("plezzy-reveal-glow");
  const revealBunny = document.getElementById("plezzy-reveal-bunny");
  const revealWordmark = document.getElementById("plezzy-reveal-wordmark");
  const revealSoon = document.getElementById("plezzy-reveal-soon");
  const revealShopBtn = document.getElementById("plezzy-reveal-shop-btn");
  const ageModal = document.getElementById("plezzy-age-modal");
  const ageConfirmBtn = document.getElementById("plezzy-age-confirm");
  const ageCancelBtn = document.getElementById("plezzy-age-cancel");
  const ageDeniedEl = document.getElementById("plezzy-age-denied");
  const fbWrap = document.getElementById("plezzy-jelly-fallback");
  const fbJelly = document.getElementById("fb-jelly");
  const fbPlate = document.getElementById("fb-plate");
  const appRoot = document.getElementById("root");

  const isFinePointer = window.matchMedia && window.matchMedia("(pointer: fine)").matches;
  let revealStarted = false;
  let finished = false;
  let spoonVisible = false;
  let spoonPaused = false;
  let modalOpen = false;
  let enteredSite = false;
  let deniedActive = false;
  let sceneHandle = null;

  function blockStoreDom() {
    if (appRoot) {
      appRoot.style.setProperty("display", "none", "important");
      appRoot.setAttribute("aria-hidden", "true");
    }
    document.documentElement.style.overflow = "hidden";
    document.body.style.overflow = "hidden";
  }

  function showDeniedScreen(doRedirect) {
    deniedActive = true;
    modalOpen = false;
    finished = true;
    root.dataset.ageGate = "denied";
    root.classList.remove("spoon-active", "modal-open", "is-exiting");
    root.classList.add("is-denied");
    root.style.display = "flex";
    root.style.opacity = "1";
    root.style.transform = "none";
    root.style.pointerEvents = "auto";

    blockStoreDom();

    if (spoonEl) spoonEl.classList.remove("visible");
    if (mobileSpoon) mobileSpoon.classList.add("hidden");
    if (canvas) canvas.style.display = "none";
    if (fbWrap) fbWrap.style.display = "none";
    if (revealEl) revealEl.style.display = "none";
    if (ageModal) {
      ageModal.classList.remove("is-open");
      ageModal.setAttribute("aria-hidden", "true");
    }
    if (ageDeniedEl) {
      ageDeniedEl.classList.add("is-open");
      ageDeniedEl.setAttribute("aria-hidden", "false");
    }
    if (sceneHandle && typeof sceneHandle.destroy === "function") {
      try { sceneHandle.destroy(); } catch (e) {}
      sceneHandle = null;
    }

    document.title = "Access Restricted — 21+ Only";

    if (doRedirect) {
      setTimeout(() => {
        try {
          window.location.replace(EXIT_REDIRECT_URL);
        } catch (e) {
          try { window.location.href = EXIT_REDIRECT_URL; } catch (err) {}
        }
      }, 480);
    }
  }

  // Strictly block anyone who previously cancelled 21+ verification (even via ?view=store or Back button)
  if (isAgeDenied()) {
    showDeniedScreen(false);
    return;
  }

  // Guard bfcache restores on Safari/Chrome Back button
  window.addEventListener("pageshow", () => {
    if (isAgeDenied() && !isAdminRoute) {
      showDeniedScreen(false);
    }
  });

  // Direct store bypass (?view=store) OR already verified during this browser session
  if (params.get("view") === "store" || isAgeVerified()) {
    root.style.display = "none";
    document.documentElement.style.overflow = "";
    document.body.style.overflow = "";
    if (document.title && document.title.toLowerCase().includes("coming soon")) {
      document.title = "PLEZZY";
    }
    return;
  }

  // Lock page scroll strictly while on the coming-soon / age-gate experience
  document.documentElement.style.setProperty("overflow", "hidden", "important");
  document.body.style.setProperty("overflow", "hidden", "important");

  // ── Spoon Cursor Tracking (desktop only, strictly scoped to landing) ────
  if (isFinePointer && spoonEl) {
    root.classList.add("spoon-active");

    let tx = -200, ty = -200;
    let cx = -200, cy = -200;
    let spoonRaf = null;

    const moveSpoon = (e) => {
      if (finished || spoonPaused || modalOpen) return;
      tx = e.clientX;
      ty = e.clientY;
      if (!spoonVisible) {
        cx = tx;
        cy = ty;
        spoonVisible = true;
        spoonEl.classList.add("visible");
      }
    };

    const leaveWindow = () => {
      spoonEl.classList.remove("visible");
      spoonVisible = false;
    };

    let spoonLast = performance.now();
    const spoonTick = (now = performance.now()) => {
      const follow = 1 - Math.exp(-26 * Math.min(0.05, Math.max(0, now - spoonLast) / 1000));
      spoonLast = now;
      if (finished) {
        spoonRaf = null;
        return;
      }
      if (!spoonPaused && !modalOpen) {
        cx += (tx - cx) * follow;
        cy += (ty - cy) * follow;
        spoonEl.style.transform = `translate3d(${cx.toFixed(1)}px, ${cy.toFixed(1)}px, 0)`;
      }
      spoonRaf = requestAnimationFrame(spoonTick);
    };

    root.addEventListener("pointermove", moveSpoon, { passive: true });
    document.addEventListener("pointerleave", leaveWindow);
    spoonRaf = requestAnimationFrame(spoonTick);

    // Restore crisp normal pointer when hovering the Shop Now button
    const pauseForControl = (el) => {
      if (!el) return;
      el.addEventListener("pointerenter", () => {
        spoonPaused = true;
        spoonEl.classList.remove("visible");
        spoonVisible = false;
        root.classList.remove("spoon-active");
      });
      el.addEventListener("pointerleave", () => {
        if (finished || modalOpen) return;
        spoonPaused = false;
        root.classList.add("spoon-active");
      });
    };
    pauseForControl(revealShopBtn);
  }

  function playSpoonScoop(biteNum) {
    if (mobileSpoon) mobileSpoon.classList.add("hidden");
    if (!spoonEl || !isFinePointer) return;
    spoonEl.classList.add("is-scooping");
    setTimeout(() => {
      spoonEl.classList.add("has-jelly-drop");
    }, 120);
    setTimeout(() => {
      spoonEl.classList.remove("is-scooping");
    }, 280);
    setTimeout(() => {
      if (biteNum < 4) spoonEl.classList.remove("has-jelly-drop");
    }, 900);
  }

  function enterWebsite() {
    if (enteredSite || deniedActive) return;
    enteredSite = true;
    modalOpen = false;

    writeStorage(window.sessionStorage, AGE_VERIFIED_KEY, "true");
    removeStorage(window.sessionStorage, AGE_DENIED_KEY);
    removeStorage(window.localStorage, AGE_DENIED_KEY);

    if (ageModal) {
      ageModal.classList.remove("is-open");
      ageModal.setAttribute("aria-hidden", "true");
    }

    root.dataset.entered = "true";
    root.dataset.ageGate = "verified";
    root.classList.remove("spoon-active", "modal-open");
    root.classList.add("is-exiting");
    root.style.pointerEvents = "none";

    // Reveal main storefront cleanly and restore scrolling
    if (appRoot) {
      appRoot.style.removeProperty("display");
      appRoot.removeAttribute("aria-hidden");
    }
    document.documentElement.style.overflow = "";
    document.body.style.overflow = "";
    if (document.title && document.title.toLowerCase().includes("coming soon")) {
      document.title = "PLEZZY";
    }

    const finalizeHide = () => {
      root.style.display = "none";
      if (sceneHandle && typeof sceneHandle.destroy === "function") {
        try { sceneHandle.destroy(); } catch (e) {}
        sceneHandle = null;
      }
    };

    const gsap = window.gsap;
    if (gsap) {
      gsap.to(root, {
        opacity: 0,
        scale: 1.03,
        duration: 0.92,
        ease: "power2.inOut",
        onComplete: finalizeHide
      });
    } else {
      root.style.transition = "opacity 0.92s cubic-bezier(0.22, 1, 0.36, 1), transform 0.92s cubic-bezier(0.22, 1, 0.36, 1)";
      root.style.opacity = "0";
      root.style.transform = "scale(1.03)";
      setTimeout(finalizeHide, 960);
    }
  }

  function openAgeModal(e) {
    if (e && typeof e.stopPropagation === "function") e.stopPropagation();
    if (enteredSite || deniedActive || !ageModal) return;
    modalOpen = true;
    root.dataset.ageGate = "open";
    root.classList.add("modal-open");
    root.classList.remove("spoon-active");
    if (spoonEl) spoonEl.classList.remove("visible");
    spoonVisible = false;

    ageModal.classList.add("is-open");
    ageModal.setAttribute("aria-hidden", "false");

    setTimeout(() => {
      if (ageConfirmBtn && modalOpen) ageConfirmBtn.focus();
    }, 120);
  }

  function closeAgeModal() {
    if (deniedActive || enteredSite || !ageModal) return;
    modalOpen = false;
    root.dataset.ageGate = "closed";
    root.classList.remove("modal-open");
    ageModal.classList.remove("is-open");
    ageModal.setAttribute("aria-hidden", "true");
    if (!finished && isFinePointer && !spoonPaused) {
      root.classList.add("spoon-active");
    }
  }

  function handleAgeCancel() {
    writeStorage(window.sessionStorage, AGE_DENIED_KEY, "true");
    writeStorage(window.localStorage, AGE_DENIED_KEY, "true");
    removeStorage(window.sessionStorage, AGE_VERIFIED_KEY);
    showDeniedScreen(true);
  }

  if (revealShopBtn) {
    revealShopBtn.addEventListener("click", openAgeModal);
  }
  if (ageConfirmBtn) {
    ageConfirmBtn.addEventListener("click", enterWebsite);
  }
  if (ageCancelBtn) {
    ageCancelBtn.addEventListener("click", handleAgeCancel);
  }
  if (ageModal) {
    ageModal.addEventListener("click", (e) => {
      if (e.target === ageModal) closeAgeModal();
    });
  }
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && modalOpen) {
      closeAgeModal();
    }
  });

  function runFinalReveal() {
    if (revealStarted || deniedActive) return;
    revealStarted = true;
    finished = true;

    // Softly retire spoon cursor; show reveal button underneath COMING SOON
    root.classList.remove("spoon-active");
    if (spoonEl) spoonEl.classList.remove("visible");
    if (mobileSpoon) mobileSpoon.classList.add("hidden");
    if (canvas) {
      canvas.style.pointerEvents = "none";
      canvas.setAttribute("tabindex", "-1");
    }
    // is-revealing pauses the button's own CSS transitions so they don't fight the reveal
    if (revealEl) revealEl.classList.add("is-shown", "is-revealing");
    const endReveal = () => revealEl && revealEl.classList.remove("is-revealing");

    const gsap = window.gsap;
    if (gsap) {
      const tl = gsap.timeline({ defaults: { ease: "sine.inOut" }, onComplete: endReveal });
      tl.to(revealGlow, { opacity: 1, scale: 1.06, duration: 1.6 }, 0)
        .to(revealBunny, { opacity: 1, y: 0, scale: 1, duration: 1.2 }, 0.2)
        .to(revealWordmark, { opacity: 1, y: 0, scale: 1, duration: 1.15 }, 0.55)
        .to(revealSoon, { opacity: 1, y: 0, duration: 1.05 }, 0.95);
      if (revealShopBtn) {
        tl.to(revealShopBtn, { opacity: 1, y: 0, scale: 1, duration: 1.05 }, 1.25);
      }
    } else {
      setTimeout(() => {
        revealGlow.style.transition = "opacity 1.2s ease, transform 1.2s ease";
        revealGlow.style.opacity = "1";
        revealGlow.style.transform = "scale(1.06)";
      }, 40);
      setTimeout(() => {
        revealBunny.style.transition = "opacity 1s ease, transform 1s cubic-bezier(0.22,1,0.36,1)";
        revealBunny.style.opacity = "1";
        revealBunny.style.transform = "translateY(0) scale(1)";
      }, 360);
      setTimeout(() => {
        revealWordmark.style.transition = "opacity 1s ease, transform 1s cubic-bezier(0.22,1,0.36,1)";
        revealWordmark.style.opacity = "1";
        revealWordmark.style.transform = "translateY(0) scale(1)";
      }, 860);
      setTimeout(() => {
        revealSoon.style.transition = "opacity 0.9s ease, transform 0.9s ease";
        revealSoon.style.opacity = "1";
        revealSoon.style.transform = "translateY(0)";
      }, 1360);
      if (revealShopBtn) {
        setTimeout(() => {
          revealShopBtn.style.transition = "opacity 0.85s ease, transform 0.85s cubic-bezier(0.22,1,0.36,1)";
          revealShopBtn.style.opacity = "1";
          revealShopBtn.style.transform = "translateY(0) scale(1)";
          endReveal();
        }, 1720);
      }
    }
  }

  // Unlock Web Audio cleanly on first interaction inside the landing experience
  root.addEventListener("pointerdown", unlockJellyAudio, { passive: true, once: true });

  // ── Primary: Realistic Three.js 3D Jelly Scene ──────────────────────────
  if (canvas) {
    try {
      sceneHandle = initPlezzyJellyScene(canvas, {
        onHoverChange: (isOver) => {
          if (spoonEl && !modalOpen && !spoonPaused) spoonEl.classList.toggle("is-targeting", !!isOver);
        },
        onBite: (count) => {
          if (modalOpen || deniedActive) return;
          root.dataset.bites = String(count);
          playSpoonScoop(count);
          playJellyBiteSound(count);
        },
        onDissolveComplete: () => {
          runFinalReveal();
        }
      });
    } catch (e) {
      sceneHandle = null;
    }
  }

  // Keyboard visitors can eat the jelly too: it is the only way through to Shop Now
  const jellyKeyTarget = sceneHandle ? canvas : fbJelly;
  if (jellyKeyTarget) {
    if (!sceneHandle) {
      jellyKeyTarget.setAttribute("role", "button");
      jellyKeyTarget.setAttribute("tabindex", "0");
    }
    jellyKeyTarget.addEventListener("keydown", (e) => {
      if ((e.key !== "Enter" && e.key !== " ") || e.repeat || modalOpen || finished) return;
      e.preventDefault();
      if (sceneHandle) sceneHandle.triggerCenterBite();
      else jellyKeyTarget.dispatchEvent(new Event("pointerdown", { bubbles: true }));
    });
  }

  // ── Graceful Fallback if WebGL unavailable ──────────────────────────────
  if (!sceneHandle && fbWrap && fbJelly && fbPlate) {
    if (canvas) canvas.style.display = "none";
    fbWrap.classList.add("active");
    let fbBites = 0;
    let fbLocked = false;

    fbJelly.addEventListener("pointerenter", () => {
      if (spoonEl && !modalOpen && !spoonPaused) spoonEl.classList.add("is-targeting");
    });
    fbJelly.addEventListener("pointerleave", () => {
      if (spoonEl) spoonEl.classList.remove("is-targeting");
    });
    fbJelly.addEventListener("pointerdown", () => {
      if (fbLocked || fbBites >= 4 || modalOpen || deniedActive) return;
      fbLocked = true;
      fbBites++;
      root.dataset.bites = String(fbBites);
      playSpoonScoop(fbBites);
      playJellyBiteSound(fbBites);
      fbJelly.classList.remove("wobble");
      void fbJelly.offsetWidth;
      fbJelly.classList.add("wobble", `bite-${fbBites}`);
      if (fbBites === 4) {
        fbPlate.style.transition = "opacity 1s ease";
        fbPlate.style.opacity = "0";
        setTimeout(() => {
          fbWrap.style.display = "none";
          runFinalReveal();
        }, 900);
      } else {
        setTimeout(() => { fbLocked = false; }, 520);
      }
    });
  }

  // Expose minimal read-only handle for testing/verification
  window.__PLEZZY_JELLY__ = {
    getMode: () => (sceneHandle ? "webgl3d" : "fallback"),
    getState: () => ({
      revealStarted,
      finished,
      modalOpen,
      enteredSite,
      deniedActive,
      scene: sceneHandle ? sceneHandle.getState() : null
    }),
    bite: () => (sceneHandle ? sceneHandle.triggerCenterBite() : false),
    openAgeModal
  };
})();
