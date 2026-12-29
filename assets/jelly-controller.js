/**
 * PLEZZY Interactive Jelly Landing Controller
 * Coordinates: spoon cursor, Three.js 3D jelly scene, CSS fallback,
 * strict 4-click bite guard, and GSAP final brand reveal sequence.
 */
import { initPlezzyJellyScene } from "./jelly-scene.js?v=20261229_jelly_v3";
import { playJellyBiteSound, unlockJellyAudio } from "./jelly-audio.js?v=20261229_jelly_v3";

(function () {
  const root = document.getElementById("plezzy-jelly-landing");
  if (!root) return;
  root.dataset.bites = "0";

  // Never trap /admin, ?admin, #admin, or ?view=store behind the coming-soon screen
  const pathname = (window.location.pathname || "").toLowerCase();
  const params = new URLSearchParams(window.location.search || "");
  const bypass =
    pathname.startsWith("/admin") ||
    params.has("admin") ||
    params.get("view") === "admin" ||
    window.location.hash === "#admin" ||
    params.get("view") === "store";

  if (bypass) {
    root.style.display = "none";
    document.documentElement.style.overflow = "";
    document.body.style.overflow = "";
    return;
  }

  // Lock page scroll strictly while on the single-screen coming-soon experience
  document.documentElement.style.overflow = "hidden";
  document.body.style.overflow = "hidden";

  const canvas = document.getElementById("plezzy-jelly-canvas");
  const spoonEl = document.getElementById("plezzy-spoon-cursor");
  const mobileSpoon = document.getElementById("plezzy-mobile-spoon");
  const revealEl = document.getElementById("plezzy-reveal");
  const revealGlow = document.getElementById("plezzy-reveal-glow");
  const revealBunny = document.getElementById("plezzy-reveal-bunny");
  const revealWordmark = document.getElementById("plezzy-reveal-wordmark");
  const revealSoon = document.getElementById("plezzy-reveal-soon");
  const fbWrap = document.getElementById("plezzy-jelly-fallback");
  const fbJelly = document.getElementById("fb-jelly");
  const fbPlate = document.getElementById("fb-plate");

  const isFinePointer = window.matchMedia && window.matchMedia("(pointer: fine)").matches;
  let revealStarted = false;
  let finished = false;
  let spoonVisible = false;
  let sceneHandle = null;

  // ── Spoon Cursor Tracking (desktop only, strictly scoped to landing) ────
  if (isFinePointer && spoonEl) {
    root.classList.add("spoon-active");

    let tx = -200, ty = -200;
    let cx = -200, cy = -200;
    let spoonRaf = null;

    const moveSpoon = (e) => {
      if (finished) return;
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

    const spoonTick = () => {
      if (finished) {
        spoonRaf = null;
        return;
      }
      // Crisp, near-instant tracking with just a whisper of silkiness
      cx += (tx - cx) * 0.42;
      cy += (ty - cy) * 0.42;
      spoonEl.style.transform = `translate3d(${cx.toFixed(1)}px, ${cy.toFixed(1)}px, 0)`;
      spoonRaf = requestAnimationFrame(spoonTick);
    };

    root.addEventListener("pointermove", moveSpoon, { passive: true });
    document.addEventListener("pointerleave", leaveWindow);
    spoonRaf = requestAnimationFrame(spoonTick);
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

  let enteredSite = false;
  let enterTimer = null;

  function enterWebsite() {
    if (enteredSite) return;
    enteredSite = true;
    if (enterTimer) {
      clearTimeout(enterTimer);
      enterTimer = null;
    }

    root.dataset.entered = "true";
    root.classList.remove("is-reveal-ready", "spoon-active");
    root.classList.add("is-exiting");
    root.style.pointerEvents = "none";

    // Restore scrolling immediately as the curtain dissolves into the main store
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
        scale: 1.035,
        duration: 1.05,
        ease: "power2.inOut",
        onComplete: finalizeHide
      });
    } else {
      root.style.transition = "opacity 1.05s cubic-bezier(0.22, 1, 0.36, 1), transform 1.05s cubic-bezier(0.22, 1, 0.36, 1)";
      root.style.opacity = "0";
      root.style.transform = "scale(1.035)";
      setTimeout(finalizeHide, 1100);
    }
  }

  function runFinalReveal() {
    if (revealStarted) return;
    revealStarted = true;
    finished = true;

    // Softly retire spoon cursor and restore standard pointer on the reveal screen
    root.classList.remove("spoon-active");
    if (spoonEl) spoonEl.classList.remove("visible");
    if (mobileSpoon) mobileSpoon.classList.add("hidden");
    if (canvas) canvas.style.pointerEvents = "none";
    if (revealEl) revealEl.classList.add("is-shown");

    const gsap = window.gsap;
    if (gsap) {
      const tl = gsap.timeline({ defaults: { ease: "power3.out" } });
      tl.to(revealGlow, { opacity: 1, scale: 1.06, duration: 1.25, ease: "sine.out" }, 0)
        .to(revealBunny, { opacity: 1, y: 0, scale: 1, duration: 1.05 }, 0.35)
        .to(revealWordmark, { opacity: 1, y: 0, scale: 1, duration: 1.0 }, 0.85)
        .to(revealSoon, { opacity: 1, y: 0, duration: 0.9 }, 1.38);
    } else {
      // Zero-dependency CSS transition fallback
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
    }

    // Hold gracefully on the revealed logo, then smoothly transition into the main website
    // Also allow tapping/clicking during the reveal hold to enter right away
    setTimeout(() => {
      if (enteredSite) return;
      root.classList.add("is-reveal-ready");
      root.addEventListener("pointerdown", enterWebsite, { once: true });
    }, 650);

    enterTimer = setTimeout(enterWebsite, 3900);
  }

  // Unlock Web Audio cleanly on first interaction inside the landing experience
  root.addEventListener("pointerdown", unlockJellyAudio, { passive: true, once: true });

  // ── Primary: Realistic Three.js 3D Jelly Scene ──────────────────────────
  if (canvas) {
    try {
      sceneHandle = initPlezzyJellyScene(canvas, {
        onHoverChange: (isOver) => {
          if (spoonEl) spoonEl.classList.toggle("is-targeting", !!isOver);
        },
        onBite: (count) => {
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

  // ── Graceful Fallback if WebGL unavailable ──────────────────────────────
  if (!sceneHandle && fbWrap && fbJelly && fbPlate) {
    if (canvas) canvas.style.display = "none";
    fbWrap.classList.add("active");
    let fbBites = 0;
    let fbLocked = false;

    fbJelly.addEventListener("pointerenter", () => {
      if (spoonEl) spoonEl.classList.add("is-targeting");
    });
    fbJelly.addEventListener("pointerleave", () => {
      if (spoonEl) spoonEl.classList.remove("is-targeting");
    });
    fbJelly.addEventListener("pointerdown", () => {
      if (fbLocked || fbBites >= 4) return;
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
      enteredSite,
      scene: sceneHandle ? sceneHandle.getState() : null
    }),
    bite: () => (sceneHandle ? sceneHandle.triggerCenterBite() : false),
    enterWebsite
  };
})();
