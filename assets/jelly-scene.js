/**
 * PLEZZY Interactive 3D Fluted Jelly Scene (Three.js WebGL)
 * - Realistic translucent cherry/strawberry fluted gelatin mound
 * - Scalloped iridescent glass dessert plate with rainbow specular sheen
 * - Exact supplied white PLEZZY bunny + wordmark suspended inside the jelly
 * - Damped spring soft-body wobble + 3 carved scoop bites + smooth 4th-click dissolve
 */
import * as THREE from "./vendor/three.module.min.js";

const BITE_SPECS = [
  // Click 1: crisp crescent spoon-scoop out of upper-right front shoulder
  { center: new THREE.Vector3(0.86, 0.90, 0.88), radius: 0.72, depth: 0.68, scallop: 0.048, phase: 0.4, pull: new THREE.Vector3(0.62, 0.44, 0.65) },
  // Click 2: generous spoon-scoop out of left-front flank
  { center: new THREE.Vector3(-0.98, 0.72, 0.72), radius: 0.84, depth: 0.80, scallop: 0.056, phase: 1.8, pull: new THREE.Vector3(-0.72, 0.34, 0.60) },
  // Click 3: dramatic half-eaten crown & right-center scoop
  { center: new THREE.Vector3(0.24, 1.18, 0.46), radius: 1.14, depth: 0.98, scallop: 0.068, phase: 3.1, pull: new THREE.Vector3(0.22, 0.82, 0.52) },
  // Click 4: final huge scoop flattening remaining jelly right before dissolve
  { center: new THREE.Vector3(-0.08, 0.74, 0.88), radius: 1.38, depth: 1.18, scallop: 0.072, phase: 0.9, pull: new THREE.Vector3(-0.06, 0.56, 0.82) }
];

const clamp01 = (x) => Math.min(1, Math.max(0, x));
// Zero velocity at both ends, so nothing ever starts or stops abruptly
const smootherstep = (x) => {
  const t = clamp01(x);
  return t * t * t * (t * (t * 6 - 15) + 10);
};
// Frame-rate independent smoothing factor (same feel at 30, 60 and 120Hz)
const damp = (rate, dt) => 1 - Math.exp(-rate * dt);

// Where the jelly curves away from the camera, some surface normals end up edge-on or facing
// backwards, and the clearcoat gloss then draws those outline pixels black. Tilt such normals
// just enough to face the camera. Patched in the shared chunk so cloned materials get it too.
THREE.ShaderChunk.clearcoat_normal_fragment_maps += `
{
  vec3 edgeView = normalize( vViewPosition );
  normal = normalize( normal + edgeView * max( 0.0, 0.12 - dot( normal, edgeView ) ) );
  #ifdef USE_CLEARCOAT
    clearcoatNormal = normalize( clearcoatNormal + edgeView * max( 0.0, 0.12 - dot( clearcoatNormal, edgeView ) ) );
  #endif
}
`;

function createStudioEnvironment(renderer) {
  const pmrem = new THREE.PMREMGenerator(renderer);
  pmrem.compileEquirectangularShader();

  const envScene = new THREE.Scene();
  envScene.background = new THREE.Color(0xf7dff0);

  // Soft pastel dome lighting panels matching Reference Image 1 & 2
  const panels = [
    { pos: [0, 7, 1.5], rot: [Math.PI / 2, 0, 0], size: [14, 10], color: 0xffffff, intensity: 2.3 },
    { pos: [-7, 4, 3], rot: [0.3, Math.PI / 2.2, 0], size: [10, 8], color: 0xd6e8ff, intensity: 1.9 },
    { pos: [7, 4, 2.5], rot: [0.2, -Math.PI / 2.2, 0], size: [10, 8], color: 0xffd0e6, intensity: 2.0 },
    { pos: [0, 2, -8], rot: [0, 0, 0], size: [14, 9], color: 0xffe6f2, intensity: 1.6 },
    { pos: [0, -3.5, 4], rot: [-Math.PI / 2.4, 0, 0], size: [16, 8], color: 0xefd6ff, intensity: 1.3 },
    // Crisp specular highlight strip for wet gelatin gleam
    { pos: [-2.6, 5.5, 4.8], rot: [0.7, -0.4, 0], size: [3.2, 6.5], color: 0xffffff, intensity: 3.4 },
    { pos: [3.1, 4.8, 4.2], rot: [0.65, 0.5, 0], size: [2.2, 5.0], color: 0xfff0f5, intensity: 2.8 }
  ];

  panels.forEach(p => {
    const geo = new THREE.PlaneGeometry(p.size[0], p.size[1]);
    const mat = new THREE.MeshBasicMaterial({
      color: new THREE.Color(p.color).multiplyScalar(p.intensity),
      side: THREE.DoubleSide
    });
    const mesh = new THREE.Mesh(geo, mat);
    mesh.position.set(p.pos[0], p.pos[1], p.pos[2]);
    mesh.rotation.set(p.rot[0], p.rot[1], p.rot[2]);
    envScene.add(mesh);
  });

  // Subtle rainbow accent strips to drive iridescent plate reflections
  const rainbowColors = [0xffb3d9, 0xffe0b8, 0xbef2ff, 0xdbc4ff];
  rainbowColors.forEach((col, i) => {
    const m = new THREE.Mesh(
      new THREE.PlaneGeometry(6, 1.4),
      new THREE.MeshBasicMaterial({ color: new THREE.Color(col).multiplyScalar(1.8), side: THREE.DoubleSide })
    );
    const ang = (i / rainbowColors.length) * Math.PI * 2 + 0.4;
    m.position.set(Math.cos(ang) * 7.5, -0.6 + (i % 2) * 2.2, Math.sin(ang) * 7.5);
    m.lookAt(0, 0, 0);
    envScene.add(m);
  });

  const envRT = pmrem.fromScene(envScene, 0.04);
  pmrem.dispose();
  return envRT.texture;
}

function createJellyGeometry(scaleMul = 1.0, segR = 112, segH = 48) {
  const height = 1.42 * scaleMul;
  const baseR = 1.56 * scaleMul;
  const topR = 0.94 * scaleMul;
  const flutes = 10;

  const positions = [];
  const uvs = [];
  const colors = [];
  const indices = [];

  // Rows 0..segH: from center-bottom up sides to center-top
  // Build side profile with gentle rounded dome top + soft skirt base
  const ringCount = segH + 1;
  const colCount = segR + 1;

  for (let iy = 0; iy < ringCount; iy++) {
    const v = iy / segH; // 0 = base, 1 = top center
    let y = 0;
    let rProfile = 0;
    let fluteWeight = 0;

    if (v <= 0.06) {
      // Softly tucked bottom curve
      const t = v / 0.06;
      rProfile = THREE.MathUtils.lerp(0.0, baseR * 0.97, Math.sin(t * Math.PI * 0.5));
      y = (1 - Math.cos(t * Math.PI * 0.5)) * 0.04 * scaleMul;
      fluteWeight = Math.pow(t, 2) * 0.35;
    } else if (v <= 0.78) {
      // Main fluted tapering dome wall
      const t = (v - 0.06) / 0.72;
      const ease = Math.pow(t, 0.92);
      // Slight luscious outward swell at the lower skirt like Reference Image 2
      const skirt = Math.sin(t * Math.PI) * 0.095 * scaleMul * (1 - t * 0.55);
      rProfile = THREE.MathUtils.lerp(baseR, topR, ease) + skirt;
      y = 0.04 * scaleMul + t * (height * 0.84);
      fluteWeight = Math.sin(Math.min(1, t * 1.15) * Math.PI * 0.88);
    } else {
      // Pillowy rounded crown top closing cleanly to center
      const t = (v - 0.78) / 0.22;
      const ang = t * Math.PI * 0.5;
      rProfile = topR * Math.cos(ang);
      // Slight classic sunken gelatin dimple at very center
      const dimple = Math.pow(t, 2.2) * 0.08 * scaleMul;
      y = 0.04 * scaleMul + height * 0.84 + Math.sin(ang) * (height * 0.16) - dimple;
      fluteWeight = (1 - t) * (1 - t) * 0.52;
    }

    for (let ix = 0; ix < colCount; ix++) {
      const u = ix / segR;
      const theta = u * Math.PI * 2;
      // Soft pillowy flutes (raised rounded ribs matching 15.png)
      const wave = Math.cos(theta * flutes);
      const rib = (wave * 0.5 + 0.5);
      const fluteAmp = (Math.pow(rib, 0.72) * 2 - 1) * 0.105 * scaleMul * fluteWeight;
      const r = Math.max(0.001, rProfile + fluteAmp);

      const x = Math.sin(theta) * r;
      const z = Math.cos(theta) * r;
      positions.push(x, y, z);
      uvs.push(u, v);
      // Vertex color stores base cherry tint (darkens slightly inside fresh bite scoops!)
      colors.push(1.0, 1.0, 1.0);
    }
  }

  for (let iy = 0; iy < segH; iy++) {
    for (let ix = 0; ix < segR; ix++) {
      const a = iy * colCount + ix;
      const b = a + 1;
      const c = a + colCount;
      const d = c + 1;
      indices.push(a, b, d);
      indices.push(a, d, c);
    }
  }

  const geo = new THREE.BufferGeometry();
  geo.setAttribute("position", new THREE.Float32BufferAttribute(positions, 3));
  geo.setAttribute("uv", new THREE.Float32BufferAttribute(uvs, 2));
  geo.setAttribute("color", new THREE.Float32BufferAttribute(colors, 3));
  geo.setIndex(indices);
  geo.userData.colCount = colCount;
  computeSeamlessNormals(geo);
  return geo;
}

// The mesh wraps around and its first/last columns meet at the front of the jelly.
// Averaging their normals removes the faint vertical crease there.
function computeSeamlessNormals(geo) {
  geo.computeVertexNormals();
  const n = geo.attributes.normal.array;
  const cols = geo.userData.colCount;
  for (let a = 0; a < n.length; a += cols * 3) {
    const b = a + (cols - 1) * 3;
    const x = n[a] + n[b], y = n[a + 1] + n[b + 1], z = n[a + 2] + n[b + 2];
    const len = Math.sqrt(x * x + y * y + z * z) || 1;
    n[a] = n[b] = x / len;
    n[a + 1] = n[b + 1] = y / len;
    n[a + 2] = n[b + 2] = z / len;
  }
}

function createScallopedPlateGeometry() {
  const segR = 128;
  const segRad = 28;
  const maxR = 2.42;
  const lobes = 7;

  const positions = [];
  const uvs = [];
  const indices = [];

  for (let ir = 0; ir <= segRad; ir++) {
    const t = ir / segRad;
    for (let ia = 0; ia <= segR; ia++) {
      const u = ia / segR;
      const theta = u * Math.PI * 2;
      // Scalloped wavy flower-like edge inspired by 15.png
      const wave = Math.cos(theta * lobes + 0.3);
      const edgeScale = 1 + wave * 0.105 * Math.pow(t, 1.6);
      const r = t * maxR * edgeScale;

      let y = 0;
      if (t < 0.62) {
        y = -0.05 + t * 0.03;
      } else {
        const rimT = (t - 0.62) / 0.38;
        y = -0.03 + Math.pow(rimT, 1.45) * 0.30 + wave * 0.065 * rimT;
      }

      positions.push(Math.sin(theta) * r, y, Math.cos(theta) * r);
      uvs.push(u, t);
    }
  }

  const row = segR + 1;
  for (let ir = 0; ir < segRad; ir++) {
    for (let ia = 0; ia < segR; ia++) {
      const a = ir * row + ia;
      const b = a + 1;
      const c = a + row;
      const d = c + 1;
      indices.push(a, c, d);
      indices.push(a, d, b);
    }
  }

  const geo = new THREE.BufferGeometry();
  geo.setAttribute("position", new THREE.Float32BufferAttribute(positions, 3));
  geo.setAttribute("uv", new THREE.Float32BufferAttribute(uvs, 2));
  geo.setIndex(indices);
  geo.computeVertexNormals();
  return geo;
}

function createCurvedLogoGeometry(widthArcRad = 0.88, height = 0.82) {
  const segX = 40;
  const segY = 24;
  const geo = new THREE.PlaneGeometry(1, 1, segX, segY);
  const pos = geo.attributes.position;

  for (let i = 0; i < pos.count; i++) {
    const px = pos.getX(i); // -0.5..0.5
    const py = pos.getY(i); // -0.5..0.5
    const v = py + 0.5; // 0 = bottom, 1 = top
    const angle = px * widthArcRad;

    // Follow the exact front curved slope of the jelly, slightly recessed inside
    const y = 0.24 + v * height;
    const baseSlopeR = THREE.MathUtils.lerp(1.36, 1.00, Math.pow(v, 0.90)) + Math.sin(v * Math.PI) * 0.05;
    const x = Math.sin(angle) * baseSlopeR;
    const z = Math.cos(angle) * baseSlopeR;

    pos.setXYZ(i, x, y, z);
  }
  geo.computeVertexNormals();
  return geo;
}

function createSoftShadowTexture() {
  const size = 512;
  const c = document.createElement("canvas");
  c.width = size;
  c.height = size;
  const ctx = c.getContext("2d");

  // Outer iridescent glass plate shadow
  const g1 = ctx.createRadialGradient(size * 0.5, size * 0.5, size * 0.06, size * 0.5, size * 0.5, size * 0.48);
  g1.addColorStop(0, "rgba(196, 48, 98, 0.42)");
  g1.addColorStop(0.42, "rgba(220, 96, 148, 0.22)");
  g1.addColorStop(0.72, "rgba(182, 162, 232, 0.14)");
  g1.addColorStop(1, "rgba(255, 220, 240, 0)");
  ctx.fillStyle = g1;
  ctx.fillRect(0, 0, size, size);

  // Subtle luminous strawberry caustic ring right under the jelly
  const g2 = ctx.createRadialGradient(size * 0.5, size * 0.52, size * 0.12, size * 0.5, size * 0.52, size * 0.28);
  g2.addColorStop(0, "rgba(255, 92, 138, 0.32)");
  g2.addColorStop(0.65, "rgba(255, 164, 198, 0.16)");
  g2.addColorStop(1, "rgba(255, 164, 198, 0)");
  ctx.fillStyle = g2;
  ctx.fillRect(0, 0, size, size);

  const tex = new THREE.CanvasTexture(c);
  tex.needsUpdate = true;
  return tex;
}

function createDropletTexture() {
  const size = 128;
  const c = document.createElement("canvas");
  c.width = size;
  c.height = size;
  const ctx = c.getContext("2d");
  const g = ctx.createRadialGradient(size * 0.38, size * 0.34, size * 0.04, size * 0.5, size * 0.5, size * 0.48);
  g.addColorStop(0, "rgba(255, 245, 250, 0.96)");
  g.addColorStop(0.32, "rgba(255, 128, 168, 0.85)");
  g.addColorStop(0.7, "rgba(224, 52, 108, 0.55)");
  g.addColorStop(1, "rgba(224, 52, 108, 0)");
  ctx.fillStyle = g;
  ctx.fillRect(0, 0, size, size);
  return new THREE.CanvasTexture(c);
}

export function initPlezzyJellyScene(canvas, callbacks = {}) {
  const { onHoverChange, onBite, onDissolveComplete, onReady } = callbacks;

  let renderer;
  try {
    renderer = new THREE.WebGLRenderer({
      canvas,
      antialias: true,
      alpha: true,
      powerPreference: "high-performance"
    });
  } catch (err) {
    return null;
  }

  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
  renderer.toneMapping = THREE.ACESFilmicToneMapping;
  renderer.toneMappingExposure = 1.08;
  renderer.outputColorSpace = THREE.SRGBColorSpace;

  const scene = new THREE.Scene();
  const envTex = createStudioEnvironment(renderer);
  scene.environment = envTex;

  // Elevated 3/4 dessert photography camera matching Reference Image 2
  const camera = new THREE.PerspectiveCamera(34, 1, 0.1, 40);
  camera.position.set(0, 2.35, 6.25);
  camera.lookAt(0, 0.56, 0);

  // Studio Lights
  const hemi = new THREE.HemisphereLight(0xfff4fb, 0xdcbde8, 1.15);
  scene.add(hemi);

  const keyLight = new THREE.DirectionalLight(0xfff9fc, 2.2);
  keyLight.position.set(-2.8, 6.2, 5.2);
  scene.add(keyLight);

  const rimLight = new THREE.DirectionalLight(0xffb6d6, 1.45);
  rimLight.position.set(4.2, 3.6, -4.0);
  scene.add(rimLight);

  const blueFill = new THREE.DirectionalLight(0xcbe2ff, 1.15);
  blueFill.position.set(-4.5, 2.5, -2.5);
  scene.add(blueFill);

  const heroPoint = new THREE.PointLight(0xffedf4, 1.8, 12);
  heroPoint.position.set(1.6, 2.8, 3.4);
  scene.add(heroPoint);

  // Root Assembly
  const stageGroup = new THREE.Group();
  stageGroup.position.set(0, -0.18, 0);
  scene.add(stageGroup);

  // Soft tinted caustic shadow under plate & jelly
  const shadowMat = new THREE.MeshBasicMaterial({
    map: createSoftShadowTexture(),
    transparent: true,
    opacity: 0.92,
    depthWrite: false
  });
  const shadowPlane = new THREE.Mesh(new THREE.PlaneGeometry(5.8, 4.9), shadowMat);
  shadowPlane.rotation.x = -Math.PI / 2;
  shadowPlane.position.y = -0.12;
  shadowPlane.renderOrder = -1;
  stageGroup.add(shadowPlane);

  // Transparent Iridescent Scalloped Glass Dessert Plate (single-pass crisp 60fps glass)
  const plateGeo = createScallopedPlateGeometry();
  const plateMat = new THREE.MeshPhysicalMaterial({
    color: new THREE.Color(0xfff4fa),
    emissive: new THREE.Color(0xdfb8e8),
    emissiveIntensity: 0.10,
    transparent: true,
    opacity: 0.54,
    roughness: 0.04,
    metalness: 0.14,
    ior: 1.52,
    reflectivity: 1.0,
    iridescence: 1.0,
    iridescenceIOR: 1.38,
    iridescenceThicknessRange: [180, 560],
    clearcoat: 1.0,
    clearcoatRoughness: 0.025,
    envMapIntensity: 2.35,
    side: THREE.DoubleSide
  });
  const plateMesh = new THREE.Mesh(plateGeo, plateMat);
  plateMesh.position.y = -0.02;
  plateMesh.renderOrder = 0;
  stageGroup.add(plateMesh);

  // Subtle rainbow specular rim ring on plate edge
  const plateRimMat = new THREE.MeshPhysicalMaterial({
    color: 0xffffff,
    emissive: new THREE.Color(0xd2e8ff),
    emissiveIntensity: 0.08,
    transparent: true,
    opacity: 0.34,
    roughness: 0.04,
    metalness: 0.22,
    iridescence: 1.0,
    iridescenceIOR: 1.5,
    iridescenceThicknessRange: [220, 620],
    envMapIntensity: 2.5,
    depthWrite: false,
    side: THREE.DoubleSide
  });
  const plateRim = new THREE.Mesh(plateGeo, plateRimMat);
  plateRim.position.y = -0.005;
  plateRim.scale.set(1.002, 1.012, 1.002);
  plateRim.renderOrder = 1;
  stageGroup.add(plateRim);

  // Jelly Physics Pivot Group (sits on plate base)
  const jellyPivot = new THREE.Group();
  jellyPivot.position.y = 0.0;
  stageGroup.add(jellyPivot);

  // 1. Deep translucent strawberry-cherry inner glow core (adds gelatin depth & refraction warmth)
  const innerGeo = createJellyGeometry(0.90, 72, 32);
  const innerBasePos = new Float32Array(innerGeo.attributes.position.array);
  const innerMat = new THREE.MeshPhysicalMaterial({
    color: new THREE.Color(0xe61e5a),
    emissive: new THREE.Color(0xb81042),
    emissiveIntensity: 0.42,
    roughness: 0.18,
    metalness: 0.0,
    transparent: true,
    opacity: 0.68,
    clearcoat: 0.6,
    clearcoatRoughness: 0.08,
    depthWrite: false
  });
  const innerMesh = new THREE.Mesh(innerGeo, innerMat);
  innerMesh.position.y = 0.03;
  innerMesh.renderOrder = 1;
  jellyPivot.add(innerMesh);

  // 2. Exact Embedded PLEZZY Bunny + Wordmark INSIDE the front wall of the jelly
  const texLoader = new THREE.TextureLoader();
  const logoGeo = createCurvedLogoGeometry(0.86, 0.78);
  const logoUniforms = {
    uMap: { value: null },
    uTime: { value: 0 },
    uWobble: { value: new THREE.Vector2(0, 0) },
    uOpacity: { value: 0.0 }
  };
  let logoOpacity = 0;
  let logoOpacityTarget = 0;

  texLoader.load("/assets/plezzy-jelly-full-v7.png", (tex) => {
    tex.colorSpace = THREE.SRGBColorSpace;
    tex.anisotropy = renderer.capabilities.getMaxAnisotropy();
    tex.minFilter = THREE.LinearMipmapLinearFilter;
    tex.magFilter = THREE.LinearFilter;
    logoUniforms.uMap.value = tex;
    logoOpacityTarget = 1; // fade in once loaded instead of popping
    if (onReady) onReady();
  });

  const logoMat = new THREE.ShaderMaterial({
    uniforms: logoUniforms,
    transparent: true,
    depthWrite: false,
    side: THREE.DoubleSide,
    vertexShader: `
      uniform float uTime;
      uniform vec2 uWobble;
      varying vec2 vUv;
      void main() {
        vUv = uv;
        vec3 p = position;
        float h = clamp(p.y / 1.3, 0.0, 1.0);
        // Subtle organic refraction sway synchronized with jelly physics
        p.x += sin(p.y * 5.0 + uTime * 2.2) * 0.008 + uWobble.x * h * 0.14;
        p.z += cos(p.x * 4.5 + uTime * 1.9) * 0.008 + uWobble.y * h * 0.10;
        gl_Position = projectionMatrix * modelViewMatrix * vec4(p, 1.0);
      }
    `,
    fragmentShader: `
      uniform sampler2D uMap;
      uniform float uTime;
      uniform vec2 uWobble;
      uniform float uOpacity;
      varying vec2 vUv;
      void main() {
        // Gentle gelatin optical refraction ripple inside the logo
        vec2 warp = vec2(
          sin(vUv.y * 14.0 + uTime * 1.6) * (0.004 + abs(uWobble.x) * 0.014),
          cos(vUv.x * 12.0 + uTime * 1.3) * (0.003 + abs(uWobble.y) * 0.010)
        );
        vec4 tex = texture2D(uMap, vUv + warp);
        // Crisp luminous white tinted ever so subtly by surrounding cherry gelatin
        vec3 jellyTint = mix(vec3(1.0, 0.96, 0.98), vec3(1.0, 1.0, 1.0), 0.78);
        // Tiny frosted inner sheen sweep
        float sheen = smoothstep(0.35, 0.65, sin((vUv.x + vUv.y * 0.5) * 4.0 - uTime * 0.9) * 0.5 + 0.5) * 0.08;
        float a = tex.a * uOpacity * 0.96;
        if (a < 0.01) discard;
        gl_FragColor = vec4(jellyTint + sheen, a);
      }
    `
  });
  const logoMesh = new THREE.Mesh(logoGeo, logoMat);
  logoMesh.renderOrder = 2;
  jellyPivot.add(logoMesh);

  // 3. Outer Glossy Translucent Fluted Cherry-Strawberry Jelly Shell (single-pass physical Fresnel)
  const outerGeo = createJellyGeometry(1.0, 96, 42);
  const outerBasePos = new Float32Array(outerGeo.attributes.position.array);
  const outerMat = new THREE.MeshPhysicalMaterial({
    color: new THREE.Color(0xff4273),
    emissive: new THREE.Color(0xb01040),
    emissiveIntensity: 0.22,
    vertexColors: true,
    transparent: true,
    opacity: 0.66,
    roughness: 0.045,
    metalness: 0.04,
    ior: 1.39,
    reflectivity: 1.0,
    clearcoat: 1.0,
    clearcoatRoughness: 0.025,
    specularIntensity: 1.0,
    specularColor: new THREE.Color(0xffffff),
    iridescence: 0.35,
    iridescenceIOR: 1.36,
    iridescenceThicknessRange: [160, 420],
    sheen: 0.35,
    sheenRoughness: 0.22,
    sheenColor: new THREE.Color(0xffcfe0),
    envMapIntensity: 2.15,
    depthWrite: false
  });
  const outerMesh = new THREE.Mesh(outerGeo, outerMat);
  outerMesh.renderOrder = 3;
  jellyPivot.add(outerMesh);

  // 4. Delicate Specular Crown Gloss Highlight (subtle floating sheen inside top dome)
  const glossMat = new THREE.MeshBasicMaterial({
    color: 0xffffff,
    transparent: true,
    opacity: 0.16,
    depthWrite: false
  });
  const glossMesh = new THREE.Mesh(new THREE.SphereGeometry(0.42, 24, 16), glossMat);
  glossMesh.scale.set(1.3, 0.22, 0.75);
  glossMesh.position.set(-0.34, 1.33, 0.42);
  glossMesh.rotation.set(0.18, -0.45, 0.22);
  glossMesh.renderOrder = 4;
  jellyPivot.add(glossMesh);

  // 5. Dissolution / Bite Shimmer Droplets (subtle pink-gloss particles on bites & final melt)
  const dropCount = 46;
  const dropPositions = new Float32Array(dropCount * 3);
  const dropVelocities = [];
  const dropLife = new Float32Array(dropCount);
  const dropAge = new Float32Array(dropCount);
  for (let i = 0; i < dropCount; i++) {
    dropPositions[i * 3 + 1] = -99;
    dropVelocities.push(new THREE.Vector3());
    dropLife[i] = 0;
  }
  const dropGeo = new THREE.BufferGeometry();
  dropGeo.setAttribute("position", new THREE.BufferAttribute(dropPositions, 3));
  const dropColors = new Float32Array(dropCount * 4).fill(1); // alpha channel fades each droplet
  dropGeo.setAttribute("color", new THREE.BufferAttribute(dropColors, 4));
  const dropMat = new THREE.PointsMaterial({
    map: createDropletTexture(),
    size: 0.24,
    vertexColors: true,
    transparent: true,
    opacity: 0.9,
    depthWrite: false,
    blending: THREE.NormalBlending
  });
  const dropPoints = new THREE.Points(dropGeo, dropMat);
  dropPoints.renderOrder = 5;
  dropPoints.frustumCulled = false;
  stageGroup.add(dropPoints);

  function spawnDroplets(origin, count, power = 1.0) {
    let spawned = 0;
    for (let i = 0; i < dropCount && spawned < count; i++) {
      if (dropLife[i] <= 0) {
        const ang = Math.random() * Math.PI * 2;
        const spread = (0.1 + Math.random() * 0.45) * power;
        dropPositions[i * 3] = origin.x + (Math.random() - 0.5) * 0.45;
        dropPositions[i * 3 + 1] = origin.y + (Math.random() - 0.3) * 0.35;
        dropPositions[i * 3 + 2] = origin.z + (Math.random() - 0.5) * 0.45;
        dropVelocities[i].set(
          Math.cos(ang) * spread * 1.1,
          (0.65 + Math.random() * 1.35) * power,
          Math.sin(ang) * spread * 1.1
        );
        dropLife[i] = 0.8 + Math.random() * 0.75;
        dropAge[i] = 0;
        dropColors[i * 4 + 3] = 0;
        spawned++;
      }
    }
    dropGeo.attributes.position.needsUpdate = true;
    dropGeo.attributes.color.needsUpdate = true;
  }

  // 6. Detached Scooped Jelly Chunks (physical glossy spoonful blobs lifted off on each bite)
  const chunkMat = new THREE.MeshPhysicalMaterial({
    color: new THREE.Color(0xff3a6c),
    emissive: new THREE.Color(0xa80e3b),
    emissiveIntensity: 0.28,
    transparent: true,
    opacity: 0.84,
    roughness: 0.05,
    metalness: 0.02,
    clearcoat: 1.0,
    clearcoatRoughness: 0.03,
    iridescence: 0.28,
    iridescenceIOR: 1.36,
    envMapIntensity: 2.0,
    depthWrite: false
  });
  // Invisible speck using the chunk material: compiles its shader up front so the
  // first bite does not stall while the GPU program is built
  const warmMesh = new THREE.Mesh(new THREE.SphereGeometry(0.001, 4, 3), chunkMat);
  warmMesh.frustumCulled = false;
  warmMesh.position.y = 0.4;
  stageGroup.add(warmMesh);

  const detachedChunks = [];
  function createJellyChunkMesh(radiusX, radiusY, radiusZ) {
    const geo = new THREE.SphereGeometry(1, 20, 14);
    const pos = geo.attributes.position;
    for (let i = 0; i < pos.count; i++) {
      const px = pos.getX(i);
      const py = pos.getY(i);
      const pz = pos.getZ(i);
      // Organic curved spoonful silhouette
      const ripple = 1 + Math.sin(px * 4.2 + pz * 3.1) * 0.08 + Math.cos(py * 5.0) * 0.06;
      const scoopFlat = py < 0 ? 0.65 : 1.0;
      pos.setXYZ(i, px * radiusX * ripple, py * radiusY * scoopFlat * ripple, pz * radiusZ * ripple);
    }
    geo.computeVertexNormals();
    const m = chunkMat.clone();
    const mesh = new THREE.Mesh(geo, m);
    mesh.renderOrder = 6;
    return mesh;
  }

  function spawnScoopedChunk(origin, pullDir, sizeScale = 1.0) {
    const mesh = createJellyChunkMesh(0.28 * sizeScale, 0.21 * sizeScale, 0.24 * sizeScale);
    mesh.position.copy(origin).multiplyScalar(0.88);
    mesh.scale.setScalar(0.001);
    mesh.material.opacity = 0;
    stageGroup.add(mesh);
    detachedChunks.push({
      mesh,
      vel: new THREE.Vector3(pullDir.x * 1.45, 1.55 + sizeScale * 0.45, pullDir.z * 1.15),
      rotVel: new THREE.Vector3((Math.random() - 0.5) * 4.5, (Math.random() - 0.5) * 4.0, (Math.random() - 0.5) * 4.5),
      life: 0.95,
      maxLife: 0.95,
      wobblePhase: Math.random() * Math.PI * 2
    });
  }

  // 7. Glistening Jelly Crumbs sitting on the scalloped glass plate after bites 1..3
  const plateCrumbs = [];
  const crumbDropPlans = {
    1: [
      { target: new THREE.Vector3(1.18, 0.05, 0.96), size: [0.14, 0.08, 0.12] },
      { target: new THREE.Vector3(0.95, 0.035, 1.24), size: [0.085, 0.055, 0.075] }
    ],
    2: [
      { target: new THREE.Vector3(-1.24, 0.055, 0.84), size: [0.15, 0.085, 0.13] },
      { target: new THREE.Vector3(-0.92, 0.04, 1.16), size: [0.09, 0.05, 0.085] }
    ],
    3: [
      { target: new THREE.Vector3(0.42, 0.05, 1.38), size: [0.16, 0.08, 0.12] },
      { target: new THREE.Vector3(-0.26, 0.04, 1.44), size: [0.105, 0.06, 0.095] },
      { target: new THREE.Vector3(1.36, 0.045, 0.38), size: [0.095, 0.055, 0.085] }
    ]
  };

  function spawnPlateCrumbs(biteNum, origin) {
    const plan = crumbDropPlans[biteNum];
    if (!plan) return;
    plan.forEach((p, idx) => {
      const mesh = createJellyChunkMesh(p.size[0], p.size[1], p.size[2]);
      mesh.material.opacity = 0;
      mesh.scale.setScalar(0.001);
      mesh.position.set(
        origin.x * 0.8 + (Math.random() - 0.5) * 0.18,
        Math.max(0.28, origin.y * 0.65),
        origin.z * 0.8 + (Math.random() - 0.5) * 0.18
      );
      mesh.rotation.set(Math.random() * 0.6, Math.random() * Math.PI, Math.random() * 0.5);
      stageGroup.add(mesh);
      plateCrumbs.push({
        mesh,
        target: p.target.clone(),
        velY: 0.9 + idx * 0.25,
        landed: false,
        baseOpacity: 0.88,
        age: 0,
        squash: 0,
        squashVel: 0
      });
    });
  }

  let biteGlossImpulse = 0;
  let biteGloss = 0; // smoothed value actually rendered

  // Carve crisp, deep, scalloped spoon-scoop cavities into a copy of the jelly shape.
  // Returns the finished shape; the frame loop then eases the live mesh towards it.
  function computeBiteStage(biteCount) {
    const buildShape = (geo, baseArr, isInner) => {
      const pos = geo.attributes.position;
      const col = geo.attributes.color;
      const s = isInner ? 0.90 : 1.0;

      for (let i = 0; i < pos.count; i++) {
        let bx = baseArr[i * 3];
        let by = baseArr[i * 3 + 1];
        let bz = baseArr[i * 3 + 2];

        let cr = 1.0, cg = 1.0, cb = 1.0;

        for (let b = 0; b < biteCount && b < BITE_SPECS.length; b++) {
          const sp = BITE_SPECS[b];
          const cx = sp.center.x * s;
          const cy = sp.center.y * s;
          const cz = sp.center.z * s;
          const baseR = sp.radius * s;
          const d = sp.depth * s;

          const dx = bx - cx;
          const dy = by - cy;
          const dz = bz - cz;
          const dist = Math.sqrt(dx * dx + dy * dy + dz * dz);

          // Scalloped spoon/bite-edge modulation so cutouts look genuinely eaten, not smooth dents
          const ang = Math.atan2(dy, dx + dz * 0.4);
          const scallop = Math.sin(ang * 5.0 + sp.phase) * sp.scallop * s +
                          Math.cos(ang * 3.0 - sp.phase * 1.4) * sp.scallop * 0.48 * s;
          const r = baseR + scallop;

          if (dist < r) {
            const norm = dist / r;
            // Sharper concave spoon-bowl wall with crisp curved rim shoulder
            const bowl = Math.sqrt(Math.max(0, 1 - Math.pow(norm, 2.25)));
            const scoop = bowl * d;
            const len = Math.sqrt(bx * bx + bz * bz + (by * 0.48) * (by * 0.48)) || 1;
            const pullX = (bx / len) * 0.72 + (dx / (dist + 0.001)) * -0.28;
            const pullZ = (bz / len) * 0.72 + (dz / (dist + 0.001)) * -0.28;

            bx -= pullX * scoop * 0.94;
            bz -= pullZ * scoop * 0.94;
            by = Math.max(0.035, by - scoop * 0.62);

            // Micro spoon-drag ridge inside the cavity for wet translucent surface breakup
            const ridge = Math.sin(norm * Math.PI * 5.0 + ang * 2.0) * 0.012 * s * (1 - norm);
            bx -= (bx / len) * ridge;
            bz -= (bz / len) * ridge;

            // Rich deep translucent ruby-crimson shading inside the fresh cavity
            const wet = Math.pow(1 - norm, 1.05);
            cr = THREE.MathUtils.lerp(cr, 0.74, wet * 0.68);
            cg = THREE.MathUtils.lerp(cg, 0.14, wet * 0.82);
            cb = THREE.MathUtils.lerp(cb, 0.30, wet * 0.78);

            // Crisp glistening translucent pale-pink rim right along the torn bite edge
            if (norm > 0.78) {
              const rimHighlight = 1 - Math.abs(norm - 0.89) / 0.11;
              const rh = Math.max(0, rimHighlight);
              cr = THREE.MathUtils.lerp(cr, 1.0, rh * 0.55);
              cg = THREE.MathUtils.lerp(cg, 0.76, rh * 0.48);
              cb = THREE.MathUtils.lerp(cb, 0.86, rh * 0.48);
            }
          } else if (dist < r * 1.15) {
            // Subtle raised glossy gelatin surface-tension lip hugging the bite outline
            const edgeT = 1 - (dist - r) / (r * 0.15);
            const lip = Math.sin(edgeT * Math.PI) * 0.038 * s;
            const len = Math.sqrt(bx * bx + bz * bz) || 1;
            bx += (bx / len) * lip;
            bz += (bz / len) * lip;
            by += lip * 0.35;

            cr = THREE.MathUtils.lerp(cr, 1.0, edgeT * 0.32);
            cg = THREE.MathUtils.lerp(cg, 0.80, edgeT * 0.25);
            cb = THREE.MathUtils.lerp(cb, 0.88, edgeT * 0.25);
          }
        }

        // Progressive realistic slumping/settling as more mass is eaten
        if (biteCount === 1) {
          by *= 0.985;
        } else if (biteCount === 2) {
          by *= 0.945;
          bx *= 1.02;
          bz *= 1.02;
        } else if (biteCount === 3) {
          by *= 0.84;
          bx *= 1.04;
          bz *= 1.04;
        } else if (biteCount >= 4) {
          by *= 0.68;
          bx *= 1.08;
          bz *= 1.08;
        }

        pos.setXYZ(i, bx, by, bz);
        if (col) col.setXYZ(i, cr, cg, cb);
      }
      computeSeamlessNormals(geo);
      return [pos.array, geo.attributes.normal.array, col.array];
    };

    return [
      buildShape(outerGeo.clone(), outerBasePos, false),
      buildShape(innerGeo.clone(), innerBasePos, true)
    ];
  }

  const biteStages = [];
  function getBiteStage(n) {
    if (!biteStages[n]) biteStages[n] = computeBiteStage(n);
    return biteStages[n];
  }
  // Prepare all four shapes one by one while idle, so a tap never waits on the maths
  let warmTimer = null;
  (function warmStage(n) {
    if (n > BITE_SPECS.length) return;
    warmTimer = setTimeout(() => {
      getBiteStage(n);
      warmStage(n + 1);
    }, 120);
  })(1);

  const liveShapes = [outerGeo, innerGeo].map((geo) =>
    ["position", "normal", "color"].map((name) => geo.attributes[name].setUsage(THREE.DynamicDrawUsage))
  );
  const MORPH_SECONDS = 0.46;
  let morph = null;

  function morphToBite(n) {
    // Start from whatever is on screen right now, even part-way through a previous bite
    morph = {
      t: 0,
      from: liveShapes.map((attrs) => attrs.map((a) => a.array.slice())),
      to: getBiteStage(n)
    };
  }

  function updateMorph(dt) {
    if (!morph) return;
    morph.t = Math.min(1, morph.t + dt / MORPH_SECONDS);
    const k = smootherstep(morph.t);
    liveShapes.forEach((attrs, g) => attrs.forEach((attr, a) => {
      const out = attr.array;
      const from = morph.from[g][a];
      const to = morph.to[g][a];
      for (let i = 0; i < out.length; i++) out[i] = from[i] + (to[i] - from[i]) * k;
      attr.needsUpdate = true;
    }));
    if (morph.t >= 1) morph = null;
  }

  // Spring physics state for realistic elastic gelatin jiggle
  const spring = {
    squashY: 0, velY: 0,
    wobbleX: 0, velX: 0,
    wobbleZ: 0, velZ: 0,
    twist: 0, velTwist: 0
  };
  let biteCount = 0;
  let isDissolving = false;
  let isDissolved = false;
  let isAnimating = false;
  let dissolveProgress = 0;
  let hoverOverJelly = false;
  let revealNotified = false;
  let pointerNDC = new THREE.Vector2(0, 0);
  const pointerSmooth = new THREE.Vector2(0, 0);
  const raycaster = new THREE.Raycaster();
  const clock = new THREE.Clock();
  let rafId = null;
  let lastTime = 0;
  let crumbFade = 1;

  // Hit-test generous jelly dome sphere so clicking feels snappy & natural
  const hitMesh = new THREE.Mesh(
    new THREE.CylinderGeometry(1.18, 1.65, 1.56, 24),
    new THREE.MeshBasicMaterial({ visible: false })
  );
  hitMesh.position.y = 0.74;
  jellyPivot.add(hitMesh);

  // Impulses are fed into the springs over a few frames rather than all at once
  const pendingKick = { y: 0, x: 0, z: 0, twist: 0 };
  function kickJiggle(sy, wx, wz, twist = 0.14) {
    pendingKick.y += sy;
    pendingKick.x += wx;
    pendingKick.z += wz;
    pendingKick.twist += twist;
  }

  // Small fixed-size steps keep the wobble identical and stable at any frame rate
  function stepSprings(dt) {
    const steps = Math.max(1, Math.ceil(dt * 240));
    const h = dt / steps;
    const feed = damp(30, h);
    for (let i = 0; i < steps; i++) {
      const ky = pendingKick.y * feed, kx = pendingKick.x * feed;
      const kz = pendingKick.z * feed, kt = pendingKick.twist * feed;
      pendingKick.y -= ky;
      pendingKick.x -= kx;
      pendingKick.z -= kz;
      pendingKick.twist -= kt;

      spring.velY += ky + (-105 * spring.squashY - 7.0 * spring.velY) * h;
      spring.squashY += spring.velY * h;
      spring.velX += kx + (-76 * spring.wobbleX - 5.6 * spring.velX) * h;
      spring.wobbleX += spring.velX * h;
      spring.velZ += kz + (-76 * spring.wobbleZ - 5.6 * spring.velZ) * h;
      spring.wobbleZ += spring.velZ * h;
      spring.velTwist += kt + (-70 * spring.twist - 6.0 * spring.velTwist) * h;
      spring.twist += spring.velTwist * h;

      plateCrumbs.forEach((c) => {
        c.squashVel += (-420 * c.squash - 9 * c.squashVel) * h;
        c.squash += c.squashVel * h;
      });
    }
  }

  // If the device cannot keep up, render slightly fewer pixels instead of dropping frames
  let pixelRatio = Math.min(window.devicePixelRatio || 1, 2);
  let slowTime = 0;
  let slowFrames = 0;
  function tunePixelRatio(rawDt) {
    if (rawDt > 0.25 || document.hidden) return; // returning from a background tab
    slowTime += rawDt;
    if (++slowFrames < 45) return;
    const average = slowTime / slowFrames;
    slowTime = 0;
    slowFrames = 0;
    const floor = Math.min(pixelRatio, 1.25);
    if (average > 1 / 45 && pixelRatio > floor && !morph && !isDissolving) {
      pixelRatio = Math.max(floor, pixelRatio * 0.8);
      renderer.setPixelRatio(pixelRatio);
    }
  }

  function getCameraRest() {
    const w = canvas.clientWidth || window.innerWidth;
    const h = canvas.clientHeight || window.innerHeight;
    const aspect = w / Math.max(1, h);

    if (h < 520 && aspect > 1.25) {
      // Short landscape phones (e.g. rotated mobile)
      return { y: 2.38, z: 7.25, lookY: 0.44 };
    }
    if (aspect < 0.54) {
      // Ultra-narrow portrait phones (320px–390px)
      return { y: 2.66, z: 9.85, lookY: 0.36 };
    }
    if (aspect < 0.75) {
      // Standard portrait phones
      return { y: 2.56, z: 8.65, lookY: 0.40 };
    }
    if (aspect < 1.12) {
      // Tablets, iPads & foldables
      return { y: 2.44, z: 7.35, lookY: 0.48 };
    }
    // Laptops & widescreen desktops
    return { y: 2.28, z: 6.18, lookY: 0.48 };
  }

  function resize() {
    const w = canvas.clientWidth || window.innerWidth;
    const h = canvas.clientHeight || window.innerHeight;
    renderer.setSize(w, h, false);
    camera.aspect = w / Math.max(1, h);

    const rest = getCameraRest();
    camera.position.set(0, rest.y, rest.z);
    camera.lookAt(0, rest.lookY, 0);
    camera.updateProjectionMatrix();
  }
  resize();
  window.addEventListener("resize", resize);

  function checkHit(clientX, clientY) {
    if (isDissolving || isDissolved) return null;
    const rect = canvas.getBoundingClientRect();
    pointerNDC.x = ((clientX - rect.left) / rect.width) * 2 - 1;
    pointerNDC.y = -((clientY - rect.top) / rect.height) * 2 + 1;
    // Use current positions even if no frame has been drawn yet, so early taps still count
    camera.updateMatrixWorld();
    hitMesh.updateWorldMatrix(true, false);
    raycaster.setFromCamera(pointerNDC, camera);
    const hits = raycaster.intersectObject(hitMesh, false);
    return hits.length > 0 ? hits[0] : null;
  }

  function handlePointerMove(e) {
    if (isDissolving || isDissolved) {
      if (hoverOverJelly) {
        hoverOverJelly = false;
        if (onHoverChange) onHoverChange(false);
      }
      return;
    }
    const hit = checkHit(e.clientX, e.clientY);
    const nowOver = !!hit;
    if (nowOver !== hoverOverJelly) {
      hoverOverJelly = nowOver;
      if (onHoverChange) onHoverChange(nowOver);
      if (nowOver) {
        // Tiny playful hover quiver
        kickJiggle(-0.65, (Math.random() - 0.5) * 0.5, (Math.random() - 0.5) * 0.4, 0.05);
      }
    }
  }

  let baseGlossOpacity = 0.16;
  let glossOpacity = 0.16;

  function triggerBite(clientX, clientY) {
    if (isAnimating || isDissolving || isDissolved || biteCount >= 4) return false;
    isAnimating = true;
    biteCount += 1;
    const current = biteCount;

    const spec = BITE_SPECS[current - 1];
    if (onBite) onBite(current, clientX, clientY);

    // Slight scoop lead-in matching the spoon dip animation
    setTimeout(() => {
      morphToBite(current);
      biteGlossImpulse = 1.0;

      // Subtle quiver ripple on any jelly crumbs already resting on the plate
      plateCrumbs.forEach(c => {
        c.squashVel += 2.6;
      });

      if (current === 1) {
        kickJiggle(-2.6, 1.55, -0.82, -0.22);
        spawnDroplets(spec.center, 10, 0.78);
        spawnScoopedChunk(spec.center, spec.pull, 0.92);
        spawnPlateCrumbs(1, spec.center);
        baseGlossOpacity = 0.13;
      } else if (current === 2) {
        kickJiggle(-3.3, -2.15, 1.25, 0.30);
        spawnDroplets(spec.center, 14, 0.92);
        spawnScoopedChunk(spec.center, spec.pull, 1.06);
        spawnPlateCrumbs(2, spec.center);
        baseGlossOpacity = 0.10;
      } else if (current === 3) {
        kickJiggle(-4.1, 2.45, -1.72, -0.38);
        spawnDroplets(spec.center, 18, 1.08);
        spawnScoopedChunk(spec.center, spec.pull, 1.22);
        spawnPlateCrumbs(3, spec.center);
        // Crown is largely eaten away on bite 3: dim floating crown sheen & expose logo slightly
        baseGlossOpacity = 0.035;
        logoOpacityTarget = 0.84;
      } else if (current === 4) {
        kickJiggle(-4.8, -2.75, 2.05, 0.46);
        spawnDroplets(new THREE.Vector3(0, 0.65, 0.4), 30, 1.32);
        spawnScoopedChunk(spec.center, spec.pull, 1.35);
        baseGlossOpacity = 0.0;
        // Hold one luscious final wobble, then smoothly melt & dissolve away
        setTimeout(() => {
          isDissolving = true;
          dissolveProgress = 0;
        }, 420);
      }
      // Lock duration prevents accidental double-click skipping stages
      setTimeout(() => {
        if (current < 4) isAnimating = false;
      }, 540);
    }, 110);

    return true;
  }

  function handlePointerDown(e) {
    if (e.button !== undefined && e.button !== 0) return;
    if (isDissolving || isDissolved) return;
    const hit = checkHit(e.clientX, e.clientY);
    if (hit) {
      triggerBite(e.clientX, e.clientY);
    }
  }

  canvas.addEventListener("pointermove", handlePointerMove, { passive: true });
  canvas.addEventListener("pointerdown", handlePointerDown);

  function animate() {
    rafId = requestAnimationFrame(animate);
    const elapsed = clock.getElapsedTime();
    const rawDt = elapsed - lastTime || 0.016;
    const dt = Math.min(0.05, Math.max(0.001, rawDt));
    lastTime = elapsed;
    tunePixelRatio(rawDt);

    stepSprings(dt);
    updateMorph(dt);
    pointerSmooth.lerp(pointerNDC, damp(5, dt));

    // Fresh-bite specular flash: eases up, then decays
    biteGlossImpulse *= Math.exp(-3.2 * dt);
    biteGloss += (biteGlossImpulse - biteGloss) * damp(14, dt);
    glossOpacity += (baseGlossOpacity - glossOpacity) * damp(6, dt);
    logoOpacity += (logoOpacityTarget - logoOpacity) * damp(5, dt);
    logoUniforms.uOpacity.value = logoOpacity;

    // Gentle living idle breathing shimmer
    const idleY = Math.sin(elapsed * 1.9) * 0.012;
    const idleTilt = Math.sin(elapsed * 1.3) * 0.010;

    let sy = 1 + spring.squashY + idleY;
    let sxz = 1 / Math.sqrt(Math.max(0.55, sy)); // Volume-preserving squash & stretch!

    // Smooth 4th-click dissolve / melt transition
    if (isDissolving && !isDissolved) {
      dissolveProgress = Math.min(1, dissolveProgress + dt / 1.7);
      const melt = smootherstep(dissolveProgress);
      const fade = 1 - smootherstep(dissolveProgress / 0.88);
      const plateFade = 1 - smootherstep((dissolveProgress - 0.15) / 0.85);

      outerMat.opacity = 0.66 * fade;
      outerMat.emissiveIntensity = (0.22 + biteGloss * 0.18) * fade;
      innerMat.opacity = 0.68 * fade;
      innerMat.emissiveIntensity = 0.42 * fade;
      glossMat.opacity = glossOpacity * fade;
      logoUniforms.uOpacity.value = logoOpacity * (1 - smootherstep(dissolveProgress / 0.62));

      plateMat.opacity = 0.54 * plateFade;
      plateMat.emissiveIntensity = 0.10 * plateFade;
      plateRimMat.opacity = 0.34 * plateFade;
      shadowMat.opacity = 0.92 * plateFade;

      crumbFade = plateFade;

      // Melt gracefully downward while softening outward
      sy *= 1 - melt * 0.82;
      sxz *= 1 + melt * 0.14;
      stageGroup.position.y = -0.18 - melt * 0.28;

      // Hand over while the last of the jelly is still fading, so the logo grows out of it
      if (dissolveProgress >= 0.6 && !revealNotified) {
        revealNotified = true;
        if (onDissolveComplete) onDissolveComplete();
      }
      if (dissolveProgress >= 1) {
        isDissolved = true;
        stageGroup.visible = false;
      }
    } else {
      // Fresh bite wet shimmer pulse
      outerMat.emissiveIntensity = 0.22 + biteGloss * 0.18;
      glossMat.opacity = glossOpacity;
    }

    jellyPivot.scale.set(sxz, sy, sxz);
    jellyPivot.rotation.set(spring.wobbleZ * 0.20 + idleTilt, spring.twist * 0.35 + pointerSmooth.x * 0.06, spring.wobbleX * 0.20);

    // Subtle cursor-driven camera parallax for real 3D depth
    const rest = getCameraRest();
    const targetCamX = pointerSmooth.x * 0.28;
    const targetCamY = rest.y + pointerSmooth.y * 0.14;
    const camEase = damp(4, dt);
    camera.position.x += (targetCamX - camera.position.x) * camEase;
    camera.position.y += (targetCamY - camera.position.y) * camEase;
    camera.position.z += (rest.z - camera.position.z) * camEase;
    camera.lookAt(0, rest.lookY, 0);

    // Update logo refraction uniforms
    logoUniforms.uTime.value = elapsed;
    logoUniforms.uWobble.value.set(spring.wobbleX, spring.wobbleZ);

    // Update detached scooped jelly chunks (arc away on scoop & fade smoothly)
    for (let i = detachedChunks.length - 1; i >= 0; i--) {
      const ch = detachedChunks[i];
      ch.life -= dt;
      if (ch.life <= 0) {
        stageGroup.remove(ch.mesh);
        ch.mesh.geometry.dispose();
        ch.mesh.material.dispose();
        detachedChunks.splice(i, 1);
        continue;
      }
      ch.mesh.position.x += ch.vel.x * dt;
      ch.mesh.position.y += ch.vel.y * dt;
      ch.mesh.position.z += ch.vel.z * dt;
      ch.vel.y -= 2.4 * dt;
      ch.mesh.rotation.x += ch.rotVel.x * dt;
      ch.mesh.rotation.y += ch.rotVel.y * dt;
      ch.mesh.rotation.z += ch.rotVel.z * dt;

      const t = ch.life / ch.maxLife;
      const age = ch.maxLife - ch.life;
      const grow = smootherstep(age / 0.2) * (0.6 + 0.4 * smootherstep(t / 0.6));
      const wobble = 1 + Math.sin(age * 16 + ch.wobblePhase) * 0.07 * t;
      ch.mesh.scale.set(grow * wobble, grow / wobble, grow * wobble);
      ch.mesh.material.opacity = 0.88 * smootherstep(age / 0.14) * smootherstep(t / 0.65);
    }

    // Update glistening jelly crumbs dropping & jiggling on the plate
    for (let i = 0; i < plateCrumbs.length; i++) {
      const c = plateCrumbs[i];
      c.age += dt;
      const slide = damp(6.5, dt);
      c.mesh.position.x += (c.target.x - c.mesh.position.x) * slide;
      c.mesh.position.z += (c.target.z - c.mesh.position.z) * slide;
      if (!c.landed) {
        c.mesh.position.y += c.velY * dt;
        c.velY -= 6.8 * dt;
        if (c.mesh.position.y <= c.target.y) {
          c.mesh.position.y = c.target.y;
          c.landed = true;
          c.squashVel += 4.2; // flatten softly on landing, then settle
        }
      }
      const grow = smootherstep(c.age / 0.22);
      const w = 1 + c.squash;
      c.mesh.scale.set(grow * w, grow / w, grow * w);
      c.mesh.material.opacity = c.baseOpacity * grow * crumbFade;
    }

    // Update glistening droplets
    let anyDrop = false;
    for (let i = 0; i < dropCount; i++) {
      if (dropLife[i] > 0) {
        anyDrop = true;
        dropLife[i] -= dt;
        dropAge[i] += dt;
        dropColors[i * 4 + 3] = smootherstep(dropAge[i] / 0.12) * smootherstep(dropLife[i] / 0.45);
        dropPositions[i * 3] += dropVelocities[i].x * dt;
        dropPositions[i * 3 + 1] += dropVelocities[i].y * dt;
        dropPositions[i * 3 + 2] += dropVelocities[i].z * dt;
        dropVelocities[i].y -= 2.2 * dt;
        if (dropLife[i] <= 0) dropPositions[i * 3 + 1] = -99;
      }
    }
    if (anyDrop) {
      dropGeo.attributes.position.needsUpdate = true;
      dropGeo.attributes.color.needsUpdate = true;
    }

    renderer.render(scene, camera);

    // Nothing left to draw: free the GPU for the logo reveal
    if (isDissolved) {
      cancelAnimationFrame(rafId);
      rafId = null;
    }
  }
  animate();

  // Gentle welcome quiver on entry
  setTimeout(() => kickJiggle(-1.1, 0.35, -0.25, 0.08), 260);

  return {
    getState: () => ({ biteCount, isDissolving, isDissolved, isAnimating, hoverOverJelly }),
    triggerCenterBite: () => {
      const rect = canvas.getBoundingClientRect();
      return triggerBite(rect.left + rect.width * 0.5, rect.top + rect.height * 0.5);
    },
    destroy: () => {
      if (rafId !== null) cancelAnimationFrame(rafId);
      clearTimeout(warmTimer);
      window.removeEventListener("resize", resize);
      canvas.removeEventListener("pointermove", handlePointerMove);
      canvas.removeEventListener("pointerdown", handlePointerDown);
      renderer.dispose();
      envTex.dispose();
    }
  };
}
