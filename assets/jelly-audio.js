/**
 * PLEZZY Interactive Jelly — Procedural Web Audio Synthesizer
 * Generates realistic wet gelatin scoop/bite/chomp/wobble sounds per bite
 * plus a dreamy soft sparkle dissolve chime for the 4th-bite reveal.
 * Zero external audio files required; unlocks cleanly on first user gesture.
 */

let audioCtx = null;
let masterGain = null;
let noiseBuffer = null;

function ensureAudioContext() {
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    if (!audioCtx) {
      audioCtx = new Ctx();
      const comp = audioCtx.createDynamicsCompressor();
      comp.threshold.value = -14;
      comp.knee.value = 18;
      comp.ratio.value = 4;
      comp.attack.value = 0.005;
      comp.release.value = 0.12;

      masterGain = audioCtx.createGain();
      masterGain.gain.value = 0.42;

      masterGain.connect(comp);
      comp.connect(audioCtx.destination);

      // Build soft pink-tinted noise buffer (1.2s) for wet gelatin scoop texture
      const sampleRate = audioCtx.sampleRate;
      const len = Math.floor(sampleRate * 1.2);
      noiseBuffer = audioCtx.createBuffer(1, len, sampleRate);
      const data = noiseBuffer.getChannelData(0);
      let b0 = 0, b1 = 0, b2 = 0;
      for (let i = 0; i < len; i++) {
        const white = Math.random() * 2 - 1;
        b0 = 0.997 * b0 + white * 0.055;
        b1 = 0.985 * b1 + white * 0.09;
        b2 = 0.95 * b2 + white * 0.16;
        data[i] = Math.max(-1, Math.min(1, (b0 + b1 + b2 + white * 0.22) * 1.8));
      }
    }
    if (audioCtx.state === "suspended") {
      const p = audioCtx.resume();
      if (p && typeof p.catch === "function") p.catch(() => {});
    }
    return audioCtx;
  } catch (e) {
    return null;
  }
}

export function unlockJellyAudio() {
  ensureAudioContext();
}

function playWetScoop(ctx, startTime, pitchScale, duration, gainVal) {
  if (!noiseBuffer) return;
  const src = ctx.createBufferSource();
  src.buffer = noiseBuffer;

  // First bandpass: glossy wet slice sound sweeping upward as spoon carves jelly
  const bp = ctx.createBiquadFilter();
  bp.type = "bandpass";
  bp.Q.setValueAtTime(3.2, startTime);
  bp.frequency.setValueAtTime(420 * pitchScale, startTime);
  bp.frequency.exponentialRampToValueAtTime(1480 * pitchScale, startTime + duration * 0.55);
  bp.frequency.exponentialRampToValueAtTime(680 * pitchScale, startTime + duration);

  const g = ctx.createGain();
  g.gain.setValueAtTime(0.0001, startTime);
  g.gain.linearRampToValueAtTime(gainVal, startTime + 0.025);
  g.gain.exponentialRampToValueAtTime(gainVal * 0.65, startTime + duration * 0.52);
  g.gain.exponentialRampToValueAtTime(0.0001, startTime + duration);

  src.connect(bp);
  bp.connect(g);
  g.connect(masterGain);

  const offset = Math.random() * 0.4;
  src.start(startTime, offset, duration + 0.05);
}

function playChompPop(ctx, startTime, pitchScale, intensity = 1.0) {
  // Crisp juicy bite-snap transient (feels like biting into soft bouncy gelatin)
  const osc = ctx.createOscillator();
  osc.type = "triangle";
  osc.frequency.setValueAtTime(390 * pitchScale, startTime);
  osc.frequency.exponentialRampToValueAtTime(142 * pitchScale, startTime + 0.065);
  osc.frequency.exponentialRampToValueAtTime(248 * pitchScale, startTime + 0.14);

  const lp = ctx.createBiquadFilter();
  lp.type = "lowpass";
  lp.frequency.setValueAtTime(2200, startTime);
  lp.frequency.exponentialRampToValueAtTime(620, startTime + 0.16);

  const g = ctx.createGain();
  g.gain.setValueAtTime(0.0001, startTime);
  g.gain.linearRampToValueAtTime(0.46 * intensity, startTime + 0.008);
  g.gain.exponentialRampToValueAtTime(0.0001, startTime + 0.17);

  osc.connect(lp);
  lp.connect(g);
  g.connect(masterGain);
  osc.start(startTime);
  osc.stop(startTime + 0.19);

  // Subtle wet suction "shlup" harmonic right as the piece separates
  const pop = ctx.createOscillator();
  pop.type = "sine";
  const tPop = startTime + 0.055;
  pop.frequency.setValueAtTime(260 * pitchScale, tPop);
  pop.frequency.exponentialRampToValueAtTime(690 * pitchScale, tPop + 0.048);
  pop.frequency.exponentialRampToValueAtTime(420 * pitchScale, tPop + 0.11);

  const pg = ctx.createGain();
  pg.gain.setValueAtTime(0.0001, tPop);
  pg.gain.linearRampToValueAtTime(0.28 * intensity, tPop + 0.012);
  pg.gain.exponentialRampToValueAtTime(0.0001, tPop + 0.12);

  pop.connect(pg);
  pg.connect(masterGain);
  pop.start(tPop);
  pop.stop(tPop + 0.14);
}

function playGelatinWobble(ctx, startTime, pitchScale, duration, depth = 1.0) {
  const carrier = ctx.createOscillator();
  carrier.type = "sine";
  carrier.frequency.setValueAtTime(165 * pitchScale, startTime);
  carrier.frequency.exponentialRampToValueAtTime(125 * pitchScale, startTime + duration);

  const lfo = ctx.createOscillator();
  lfo.type = "sine";
  lfo.frequency.setValueAtTime(11.5, startTime);
  lfo.frequency.exponentialRampToValueAtTime(7.2, startTime + duration);

  const lfoGain = ctx.createGain();
  lfoGain.gain.setValueAtTime(36 * depth, startTime);
  lfoGain.gain.exponentialRampToValueAtTime(3.0, startTime + duration);

  lfo.connect(lfoGain);
  lfoGain.connect(carrier.frequency);

  const g = ctx.createGain();
  g.gain.setValueAtTime(0.0001, startTime);
  g.gain.linearRampToValueAtTime(0.24 * depth, startTime + 0.03);
  g.gain.exponentialRampToValueAtTime(0.0001, startTime + duration);

  carrier.connect(g);
  g.connect(masterGain);

  lfo.start(startTime);
  carrier.start(startTime);
  lfo.stop(startTime + duration + 0.03);
  carrier.stop(startTime + duration + 0.03);
}

function playRevealSparkle(ctx, startTime) {
  // Soft dreamy dessert-magic sparkle chord as the jelly melts to reveal PLEZZY
  const notes = [523.25, 659.25, 783.99, 987.77, 1174.66]; // C5 E5 G5 B5 D6
  notes.forEach((freq, idx) => {
    const t = startTime + idx * 0.085;
    const osc = ctx.createOscillator();
    osc.type = "sine";
    osc.frequency.setValueAtTime(freq, t);

    const overtone = ctx.createOscillator();
    overtone.type = "triangle";
    overtone.frequency.setValueAtTime(freq * 2, t);

    const g = ctx.createGain();
    g.gain.setValueAtTime(0.0001, t);
    g.gain.linearRampToValueAtTime(0.11, t + 0.035);
    g.gain.exponentialRampToValueAtTime(0.0001, t + 1.15);

    const og = ctx.createGain();
    og.gain.setValueAtTime(0.0001, t);
    og.gain.linearRampToValueAtTime(0.025, t + 0.02);
    og.gain.exponentialRampToValueAtTime(0.0001, t + 0.55);

    osc.connect(g);
    overtone.connect(og);
    g.connect(masterGain);
    og.connect(masterGain);

    osc.start(t);
    overtone.start(t);
    osc.stop(t + 1.25);
    overtone.stop(t + 0.65);
  });

  // Gentle glassy shimmer fizz underneath the melt
  if (noiseBuffer) {
    const src = ctx.createBufferSource();
    src.buffer = noiseBuffer;
    const hp = ctx.createBiquadFilter();
    hp.type = "highpass";
    hp.frequency.setValueAtTime(2800, startTime);
    const ng = ctx.createGain();
    ng.gain.setValueAtTime(0.0001, startTime);
    ng.gain.linearRampToValueAtTime(0.045, startTime + 0.18);
    ng.gain.exponentialRampToValueAtTime(0.0001, startTime + 0.95);
    src.connect(hp);
    hp.connect(ng);
    ng.connect(masterGain);
    src.start(startTime, 0, 1.0);
  }
}

export function playJellyBiteSound(biteNum) {
  const ctx = ensureAudioContext();
  if (!ctx) return;

  try {
    const now = ctx.currentTime;
    // Slight musical pitch & intensity progression across bites 1 → 4
    const profiles = {
      1: { pitch: 1.06, scoopDur: 0.22, scoopGain: 0.34, popInt: 0.92, wobDur: 0.32, wobDepth: 0.72 },
      2: { pitch: 0.98, scoopDur: 0.25, scoopGain: 0.40, popInt: 1.02, wobDur: 0.38, wobDepth: 0.85 },
      3: { pitch: 0.90, scoopDur: 0.29, scoopGain: 0.46, popInt: 1.12, wobDur: 0.46, wobDepth: 0.98 },
      4: { pitch: 0.84, scoopDur: 0.34, scoopGain: 0.50, popInt: 1.22, wobDur: 0.54, wobDepth: 1.08 }
    };
    const p = profiles[biteNum] || profiles[1];

    // 1. Spoon slices softly into translucent jelly
    playWetScoop(ctx, now + 0.01, p.pitch, p.scoopDur, p.scoopGain);
    // 2. Crisp juicy bite/chomp snap timed with visual bite carve
    playChompPop(ctx, now + 0.11, p.pitch, p.popInt);
    // 3. Soft playful elastic gelatin wobble right after
    playGelatinWobble(ctx, now + 0.16, p.pitch, p.wobDur, p.wobDepth);

    // 4. Final bite: extra juicy tiny gulp pop + shimmer reveal chime during dissolve
    if (biteNum >= 4) {
      playChompPop(ctx, now + 0.24, p.pitch * 1.18, 0.65);
      playRevealSparkle(ctx, now + 0.54);
    }
  } catch (e) {
    // Never interrupt visual animation if audio fails
  }
}
