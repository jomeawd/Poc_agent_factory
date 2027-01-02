/**
 * Monochrome Procedural Quadtree Bento Mosaic Engine
 * Ported from Mergachra-Chat's radial mosaic reveal effect, adapted strictly to
 * Agent Factory's black, white, and neutral grayscale enterprise palette.
 */
(function (global: Window & { AfMosaicEngine?: new (canvas: HTMLCanvasElement, badgeEl: HTMLElement | null) => { resize(): void; setActive(next: boolean): void } }) {
  'use strict';

  const TAU = Math.PI * 2;

  type ShapeOpts = {
    phase: number;
    dir: number;
    shade?: number;
    dim?: boolean;
    scale?: number;
    grid?: number;
    count?: number;
    petals?: number;
    angle?: number;
    pattern?: string;
  };

  type HeroTile = {
    c: number;
    r: number;
    span: number;
    type: string | null;
    opts?: Partial<ShapeOpts>;
  };

  type MosaicCell = {
    x: number;
    y: number;
    cx: number;
    cy: number;
    size: number;
    span: number;
    type: string | null;
    dist: number;
    opts: ShapeOpts;
  };

  function clamp(v: number, lo: number, hi: number): number {
    return v < lo ? lo : v > hi ? hi : v;
  }

  function lerp(a: number, b: number, t: number): number {
    return a + (b - a) * t;
  }

  function easeOutCubic(t: number): number {
    return 1 - Math.pow(1 - t, 3);
  }

  function easeOutBack(t: number): number {
    const c1 = 1.28;
    const c3 = c1 + 1;
    return 1 + c3 * Math.pow(t - 1, 3) + c1 * Math.pow(t - 1, 2);
  }

  function mulberry32(seed: number): () => number {
    let a = seed >>> 0;
    return function () {
      a |= 0;
      a = (a + 0x6d2b79f5) | 0;
      let t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function tone(opts: ShapeOpts, alpha = 1): string {
    const base = opts.dim ? 130 : (opts.shade ?? 225);
    const v = clamp(Math.round(base), 70, 255);
    return `rgba(${v},${v},${v},${alpha.toFixed(3)})`;
  }

  type RendererFn = (ctx: CanvasRenderingContext2D, size: number, time: number, opts: ShapeOpts) => void;

  const RENDERERS: Record<string, RendererFn> = {
    cylinderTorus(ctx, size, time, opts) {
      const R = size * 0.215;
      const tr = size * 0.115;
      const th = size * 0.098;
      const aura = ctx.createRadialGradient(0, 0, size * 0.05, 0, 0, size * 0.46);
      aura.addColorStop(0, 'rgba(255,255,255,0.16)');
      aura.addColorStop(0.6, 'rgba(255,255,255,0.05)');
      aura.addColorStop(1, 'rgba(255,255,255,0)');
      ctx.fillStyle = aura;
      ctx.beginPath();
      ctx.arc(0, 0, size * 0.46, 0, TAU);
      ctx.fill();

      const tiltX = 0.86 + Math.sin(time * 0.5 + opts.phase) * 0.1;
      const tiltY = Math.cos(time * 0.38 + opts.phase) * 0.15;
      const spin = time * 0.2 * opts.dir + opts.phase;
      const cosX = Math.cos(tiltX);
      const sinX = Math.sin(tiltX);
      const cosY = Math.cos(tiltY);
      const sinY = Math.sin(tiltY);
      const U = 36;
      const V = 14;
      const exp = 0.34;
      const sgnPow = (val: number, p: number) => Math.sign(val) * Math.pow(Math.abs(val), p);

      const verts: Array<Array<{ x: number; y: number; z: number }>> = [];
      for (let i = 0; i <= U; i++) {
        const u = (i / U) * TAU;
        const cu = Math.cos(u + spin);
        const su = Math.sin(u + spin);
        const row: Array<{ x: number; y: number; z: number }> = [];
        for (let j = 0; j <= V; j++) {
          const v = (j / V) * TAU;
          const rad = R + tr * sgnPow(Math.cos(v), exp);
          const px = rad * cu;
          const py = rad * su;
          const pz = th * sgnPow(Math.sin(v), exp);
          const y1 = py * cosX - pz * sinX;
          const z1 = py * sinX + pz * cosX;
          row.push({ x: px * cosY + z1 * sinY, y: y1, z: -px * sinY + z1 * cosY });
        }
        verts.push(row);
      }

      const faces: Array<{ p0: { x: number; y: number; z: number }; p1: { x: number; y: number; z: number }; p2: { x: number; y: number; z: number }; p3: { x: number; y: number; z: number }; zAvg: number; shade: number }> = [];
      for (let i = 0; i < U; i++) {
        for (let j = 0; j < V; j++) {
          const p0 = verts[i][j];
          const p1 = verts[i + 1][j];
          const p2 = verts[i + 1][j + 1];
          const p3 = verts[i][j + 1];
          const ax = p1.x - p0.x, ay = p1.y - p0.y, az = p1.z - p0.z;
          const bx = p3.x - p0.x, by = p3.y - p0.y, bz = p3.z - p0.z;
          let nx = ay * bz - az * by;
          let ny = az * bx - ax * bz;
          let nz = ax * by - ay * bx;
          const len = Math.hypot(nx, ny, nz) || 1;
          nx /= len; ny /= len; nz /= len;
          if (nz < -0.06) continue;
          const diff = clamp(nx * -0.35 + ny * -0.68 + nz * 0.64, -0.3, 1);
          const shade = clamp(Math.round((0.32 + 0.68 * clamp(diff * 0.78 + 0.32, 0, 1)) * 235), 40, 245);
          faces.push({ p0, p1, p2, p3, zAvg: (p0.z + p1.z + p2.z + p3.z) * 0.25, shade });
        }
      }
      faces.sort((a, b) => a.zAvg - b.zAvg);
      ctx.lineWidth = 0.65;
      for (const f of faces) {
        const fill = `rgb(${f.shade},${f.shade},${f.shade})`;
        ctx.fillStyle = fill;
        ctx.strokeStyle = fill;
        ctx.beginPath();
        ctx.moveTo(f.p0.x, f.p0.y);
        ctx.lineTo(f.p1.x, f.p1.y);
        ctx.lineTo(f.p2.x, f.p2.y);
        ctx.lineTo(f.p3.x, f.p3.y);
        ctx.closePath();
        ctx.fill();
        ctx.stroke();
      }
    },

    glowSphere(ctx, size, time, opts) {
      const r = size * (opts.scale ?? 0.3);
      const lx = Math.cos(time * 0.45 + opts.phase) * r * 0.26;
      const ly = Math.sin(time * 0.38 + opts.phase) * r * 0.2 - r * 0.16;
      const bloom = ctx.createRadialGradient(0, 0, r * 0.3, 0, 0, r * 1.6);
      bloom.addColorStop(0, 'rgba(255,255,255,0.12)');
      bloom.addColorStop(1, 'rgba(255,255,255,0)');
      ctx.fillStyle = bloom;
      ctx.beginPath();
      ctx.arc(0, 0, r * 1.6, 0, TAU);
      ctx.fill();

      const g = ctx.createRadialGradient(lx, ly, r * 0.08, 0, 0, r);
      g.addColorStop(0, 'rgba(248,248,248,0.92)');
      g.addColorStop(0.55, 'rgba(130,130,130,0.72)');
      g.addColorStop(1, 'rgba(22,22,22,0.88)');
      ctx.fillStyle = g;
      ctx.beginPath();
      ctx.arc(0, 0, r, 0, TAU);
      ctx.fill();
    },

    wireGlobe(ctx, size, time, opts) {
      const r = size * 0.33;
      const rot = time * 0.22 * opts.dir + opts.phase;
      ctx.strokeStyle = tone(opts, opts.dim ? 0.24 : 0.45);
      ctx.lineWidth = 0.85;
      ctx.beginPath();
      ctx.arc(0, 0, r, 0, TAU);
      ctx.stroke();
      for (let i = 1; i <= 3; i++) {
        const rx = r * Math.abs(Math.cos(rot + (i * Math.PI) / 4));
        ctx.beginPath();
        ctx.ellipse(0, 0, Math.max(1.5, rx), r, 0, 0, TAU);
        ctx.stroke();
      }
      for (let j = -1; j <= 1; j++) {
        const yy = j * r * 0.42;
        const ww = Math.sqrt(Math.max(0, r * r - yy * yy));
        ctx.beginPath();
        ctx.ellipse(0, yy, ww, r * 0.14, 0, 0, TAU);
        ctx.stroke();
      }
    },

    orbitalRings(ctx, size, time, opts) {
      const r = size * 0.33;
      const base = (opts.angle ?? 0) + time * 0.16 * opts.dir;
      ctx.strokeStyle = tone(opts, opts.dim ? 0.24 : 0.52);
      ctx.lineWidth = 0.95;
      for (let i = 0; i < 3; i++) {
        ctx.save();
        ctx.rotate(base + (i * Math.PI) / 3);
        ctx.beginPath();
        ctx.ellipse(0, 0, r, r * 0.36, 0, 0, TAU);
        ctx.stroke();
        ctx.restore();
      }
      ctx.fillStyle = tone(opts, 0.72);
      ctx.beginPath();
      ctx.arc(0, 0, Math.max(2, size * 0.036), 0, TAU);
      ctx.fill();
    },

    dotMatrix(ctx, size, time, opts) {
      const n = opts.grid ?? 5;
      const span = size * 0.64;
      const step = n > 1 ? span / (n - 1) : span;
      const start = -span * 0.5;
      for (let r = 0; r < n; r++) {
        for (let c = 0; c < n; c++) {
          const x = start + c * step;
          const y = start + r * step;
          const d = Math.hypot(x, y) / (span * 0.72);
          const pulse = 0.55 + 0.45 * Math.sin(time * 1.4 + opts.phase - d * 2.4);
          const rad = clamp((1 - d * 0.55) * (size / (n * 5.2)) * (0.78 + 0.22 * pulse), 0.8, 4.2);
          ctx.fillStyle = tone(opts, clamp((opts.dim ? 0.25 : 0.65) * pulse, 0.08, 0.85));
          ctx.beginPath();
          ctx.arc(x, y, rad, 0, TAU);
          ctx.fill();
        }
      }
    },

    spiroTorus(ctx, size, time, opts) {
      const count = opts.count ?? 18;
      const rOuter = size * 0.2;
      const rLoop = size * 0.14;
      const rot = time * 0.18 * opts.dir + opts.phase;
      ctx.strokeStyle = tone(opts, opts.dim ? 0.2 : 0.36);
      ctx.lineWidth = 0.75;
      for (let i = 0; i < count; i++) {
        const a = rot + (i / count) * TAU;
        ctx.beginPath();
        ctx.arc(Math.cos(a) * rOuter, Math.sin(a) * rOuter, rLoop, 0, TAU);
        ctx.stroke();
      }
    },

    coronaRing(ctx, size, time, opts) {
      const r = size * 0.28;
      const g = ctx.createRadialGradient(0, 0, r * 0.65, 0, 0, r * 1.35);
      g.addColorStop(0, 'rgba(255,255,255,0)');
      g.addColorStop(0.5, tone(opts, opts.dim ? 0.22 : 0.42));
      g.addColorStop(1, 'rgba(255,255,255,0)');
      ctx.fillStyle = g;
      ctx.beginPath();
      ctx.arc(0, 0, r * 1.35, 0, TAU);
      ctx.fill();

      ctx.strokeStyle = tone(opts, opts.dim ? 0.32 : 0.62);
      ctx.lineWidth = Math.max(1, size * 0.018);
      ctx.beginPath();
      ctx.arc(0, 0, r * (0.98 + 0.02 * Math.sin(time * 0.9 + opts.phase)), 0, TAU);
      ctx.stroke();
    },

    tiltedDome(ctx, size, time, opts) {
      const r = size * 0.31;
      ctx.save();
      ctx.rotate((opts.angle ?? 0.12) + Math.sin(time * 0.35 + opts.phase) * 0.08);
      ctx.strokeStyle = tone(opts, opts.dim ? 0.24 : 0.48);
      ctx.lineWidth = 0.9;
      for (let i = 0; i < 6; i++) {
        const t = i / 5;
        ctx.beginPath();
        ctx.ellipse(0, r * (0.4 - t * 0.72), r * (0.95 - t * 0.56), r * 0.22, 0, 0, TAU);
        ctx.stroke();
      }
      ctx.restore();
    },

    stripedDisc(ctx, size, time, opts) {
      const r = size * 0.32;
      ctx.save();
      ctx.beginPath();
      ctx.arc(0, 0, r, 0, TAU);
      ctx.clip();
      ctx.rotate(0.45 + time * 0.08 * opts.dir);
      const step = Math.max(4, size * 0.085);
      ctx.fillStyle = tone(opts, opts.dim ? 0.18 : 0.4);
      for (let y = -r * 1.4; y < r * 1.4; y += step) {
        ctx.fillRect(-r * 1.4, y, r * 2.8, step * 0.36);
      }
      ctx.restore();
      ctx.strokeStyle = tone(opts, 0.26);
      ctx.lineWidth = 0.8;
      ctx.beginPath();
      ctx.arc(0, 0, r, 0, TAU);
      ctx.stroke();
    },

    neonPrism(ctx, size, time, opts) {
      const w = size * 0.44;
      const h = size * 0.11;
      ctx.save();
      ctx.rotate((opts.angle ?? 0.18) + Math.sin(time * 0.35 + opts.phase) * 0.06);
      const g = ctx.createLinearGradient(-w, 0, w, 0);
      g.addColorStop(0, 'rgba(255,255,255,0.06)');
      g.addColorStop(0.5, 'rgba(255,255,255,0.72)');
      g.addColorStop(1, 'rgba(255,255,255,0.06)');
      ctx.fillStyle = g;
      ctx.fillRect(-w * 0.5, -h * 0.5, w, h);
      ctx.strokeStyle = 'rgba(255,255,255,0.34)';
      ctx.lineWidth = 0.8;
      ctx.strokeRect(-w * 0.5, -h * 0.5, w, h);
      ctx.restore();
    },

    wireFlower(ctx, size, time, opts) {
      const petals = opts.petals ?? 6;
      const r = size * 0.2;
      const rot = time * 0.14 * opts.dir + opts.phase;
      ctx.strokeStyle = tone(opts, opts.dim ? 0.22 : 0.45);
      ctx.lineWidth = 0.85;
      for (let i = 0; i < petals; i++) {
        ctx.save();
        ctx.rotate(rot + (i * TAU) / petals);
        ctx.beginPath();
        ctx.ellipse(r * 0.72, 0, r * 0.72, r * 0.28, 0, 0, TAU);
        ctx.stroke();
        ctx.restore();
      }
    },

    pinwheel(ctx, size, time, opts) {
      const r = size * 0.3;
      const rot = time * 0.22 * opts.dir + opts.phase;
      ctx.strokeStyle = tone(opts, opts.dim ? 0.2 : 0.42);
      ctx.lineWidth = 0.9;
      ctx.save();
      ctx.rotate(rot);
      for (let i = 0; i < 8; i++) {
        ctx.rotate(TAU / 8);
        ctx.beginPath();
        ctx.moveTo(0, 0);
        ctx.quadraticCurveTo(r * 0.45, r * 0.28, r, 0);
        ctx.stroke();
      }
      ctx.restore();
    },
  };

  const HERO_TILES: HeroTile[] = [
    { c: 0, r: 1, span: 1, type: 'orbitalRings', opts: { angle: -0.35 } },
    { c: 1, r: 1, span: 0.5, type: 'coronaRing', opts: { dim: true } },
    { c: 1.5, r: 1, span: 0.5, type: 'wireGlobe' },
    { c: 2, r: 1, span: 0.5, type: 'wireFlower', opts: { petals: 6 } },
    { c: 2.5, r: 1, span: 0.5, type: 'stripedDisc' },
    { c: 3, r: 1, span: 1, type: 'spiroTorus', opts: { count: 16 } },
    { c: 6, r: 0.5, span: 0.5, type: 'cylinderTorus' },
    { c: 8, r: 1, span: 0.5, type: 'orbitalRings' },
    { c: 8.5, r: 1, span: 0.5, type: 'stripedDisc' },
    { c: 9, r: 1, span: 2, type: 'glowSphere', opts: { scale: 0.26 } },
    { c: 11, r: 1, span: 1, type: 'orbitalRings', opts: { angle: -0.6 } },
    { c: 12, r: 1, span: 1, type: 'neonPrism', opts: { angle: 0.2 } },
    { c: 10, r: 0, span: 1, type: 'dotMatrix', opts: { grid: 7 } },
    { c: 1, r: 2, span: 2, type: null },
    { c: 3, r: 2, span: 0.5, type: 'spiroTorus', opts: { count: 14 } },
    { c: 4, r: 2, span: 1, type: 'spiroTorus', opts: { dim: true, count: 18 } },
    { c: 8, r: 2, span: 1, type: 'glowSphere', opts: { scale: 0.27 } },
    { c: 3, r: 3, span: 1, type: 'dotMatrix', opts: { grid: 5 } },
    { c: 4, r: 3, span: 1, type: 'pinwheel' },
    { c: 11, r: 3, span: 2, type: 'cylinderTorus' },
    { c: 1, r: 4, span: 1, type: 'tiltedDome', opts: { angle: 0.05 } },
    { c: 9, r: 4, span: 1, type: 'wireFlower', opts: { dim: true, petals: 6 } },
    { c: 11.5, r: 4, span: 1, type: 'glowSphere', opts: { scale: 0.29 } },
    { c: 3, r: 5, span: 2, type: 'neonPrism', opts: { angle: -0.18 } },
    { c: 8, r: 5, span: 1, type: 'wireGlobe' },
    { c: 7, r: 6, span: 2, type: 'cylinderTorus' },
    { c: 10, r: 6, span: 2, type: 'wireGlobe' },
    { c: 0, r: 7, span: 1, type: 'orbitalRings', opts: { angle: -0.45 } },
    { c: 1, r: 7, span: 1, type: 'spiroTorus', opts: { count: 18 } },
    { c: 3, r: 7, span: 1, type: 'coronaRing' },
    { c: 5, r: 7, span: 1, type: 'stripedDisc' },
    { c: 8, r: 7, span: 1, type: 'spiroTorus', opts: { count: 18 } },
  ];

  const POOL: Array<{ type: string; opts?: Partial<ShapeOpts> }> = [
    { type: 'spiroTorus', opts: { count: 16 } },
    { type: 'wireGlobe' },
    { type: 'orbitalRings' },
    { type: 'dotMatrix', opts: { grid: 5 } },
    { type: 'stripedDisc' },
    { type: 'wireFlower', opts: { petals: 6 } },
    { type: 'tiltedDome' },
    { type: 'coronaRing', opts: { dim: true } },
    { type: 'glowSphere', opts: { scale: 0.28 } },
    { type: 'pinwheel' },
  ];

  class AfMosaicEngine {
    private canvas: HTMLCanvasElement;
    private ctx: CanvasRenderingContext2D;
    private badgeEl: HTMLElement | null;
    private width = 0;
    private height = 0;
    private dpr = 1;
    private unit = 76;
    private active = false;
    private reveal = 0;
    private rafId: number | null = null;
    private lastTs = 0;
    private elapsed = 0;
    private originX = 0;
    private originY = 0;
    private maxDist = 1;
    private cells: MosaicCell[] = [];
    private reduceMotion = false;

    constructor(canvas: HTMLCanvasElement, badgeEl: HTMLElement | null) {
      this.canvas = canvas;
      const ctx = canvas.getContext('2d');
      if (!ctx) throw new Error('2D canvas unavailable');
      this.ctx = ctx;
      this.badgeEl = badgeEl;
      this.reduceMotion = typeof window !== 'undefined'
        && Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
    }

    resize(): void {
      const parent = this.canvas.parentElement;
      if (!parent) return;
      const rect = parent.getBoundingClientRect();
      this.width = Math.max(1, Math.floor(rect.width));
      this.height = Math.max(1, Math.floor(rect.height));
      this.dpr = Math.min(window.devicePixelRatio || 1, 2);
      this.canvas.width = Math.floor(this.width * this.dpr);
      this.canvas.height = Math.floor(this.height * this.dpr);
      this.unit = clamp(Math.round(this.width / 14), 60, 102);
      this.updateOrigin();
      this.buildGrid();
      if (this.reveal > 0.002) this.renderFrame(this.elapsed);
    }

    private updateOrigin(): void {
      const parent = this.canvas.parentElement;
      if (this.badgeEl && parent) {
        const sr = parent.getBoundingClientRect();
        const br = this.badgeEl.getBoundingClientRect();
        if (br.width > 0 && br.height > 0) {
          this.originX = br.left - sr.left + br.width * 0.5;
          this.originY = br.top - sr.top + br.height * 0.5;
        } else {
          this.originX = this.width * 0.5;
          this.originY = this.height * 0.36;
        }
      } else {
        this.originX = this.width * 0.5;
        this.originY = this.height * 0.36;
      }
      this.maxDist = Math.max(
        Math.hypot(this.originX, this.originY),
        Math.hypot(this.width - this.originX, this.originY),
        Math.hypot(this.originX, this.height - this.originY),
        Math.hypot(this.width - this.originX, this.height - this.originY),
        1,
      );
    }

    private buildGrid(): void {
      const u = this.unit;
      const cols = Math.ceil(this.width / u) + 1;
      const rows = Math.ceil(this.height / u) + 1;
      const halfCols = cols * 2;
      const halfRows = rows * 2;
      const occupied = Array.from({ length: halfRows }, () => new Uint8Array(halfCols));
      const cells: MosaicCell[] = [];
      const rand = mulberry32(40491);

      const mark = (hc: number, hr: number, hs: number) => {
        for (let r = hr; r < hr + hs && r < halfRows; r++) {
          for (let c = hc; c < hc + hs && c < halfCols; c++) occupied[r][c] = 1;
        }
      };
      const isFree = (hc: number, hr: number, hs: number) => {
        if (hc < 0 || hr < 0 || hc + hs > halfCols || hr + hs > halfRows) return false;
        for (let r = hr; r < hr + hs; r++) {
          for (let c = hc; c < hc + hs; c++) {
            if (occupied[r][c]) return false;
          }
        }
        return true;
      };
      const push = (c: number, r: number, span: number, type: string | null, opts?: Partial<ShapeOpts>) => {
        const x = c * u;
        const y = r * u;
        const size = span * u;
        const cx = x + size * 0.5;
        const cy = y + size * 0.5;
        const dist = Math.hypot(cx - this.originX, cy - this.originY) / this.maxDist;
        const nearBadge = Math.abs(cx - this.originX) < u * 1.1 && Math.abs(cy - this.originY) < u * 0.5;
        cells.push({
          x, y, cx, cy, size, span,
          type: nearBadge ? null : type,
          dist,
          opts: Object.assign({ phase: rand() * TAU, dir: rand() > 0.5 ? 1 : -1 }, opts ?? {}),
        });
      };

      for (const h of HERO_TILES) {
        const hc = Math.round(h.c * 2);
        const hr = Math.round(h.r * 2);
        const hs = Math.round(h.span * 2);
        if (!isFree(hc, hr, hs)) continue;
        mark(hc, hr, hs);
        push(h.c, h.r, h.span, h.type, h.opts);
      }

      for (let r = 0; r < rows; r++) {
        for (let c = 0; c < cols; c++) {
          const hc = c * 2;
          const hr = r * 2;
          if (isFree(hc, hr, 2)) {
            mark(hc, hr, 2);
            const roll = rand();
            if (roll < 0.25) {
              for (let sr = 0; sr < 2; sr++) {
                for (let sc = 0; sc < 2; sc++) {
                  if (rand() < 0.5) {
                    const pick = POOL[Math.floor(rand() * POOL.length)];
                    push(c + sc * 0.5, r + sr * 0.5, 0.5, pick.type, pick.opts);
                  } else {
                    push(c + sc * 0.5, r + sr * 0.5, 0.5, null);
                  }
                }
              }
            } else if (roll < 0.72) {
              push(c, r, 1, null);
            } else {
              const pick = POOL[Math.floor(rand() * POOL.length)];
              push(c, r, 1, pick.type, Object.assign({ dim: rand() < 0.35 }, pick.opts));
            }
          } else {
            for (let sr = 0; sr < 2; sr++) {
              for (let sc = 0; sc < 2; sc++) {
                if (isFree(hc + sc, hr + sr, 1)) {
                  mark(hc + sc, hr + sr, 1);
                  if (rand() < 0.44) {
                    const pick = POOL[Math.floor(rand() * POOL.length)];
                    push(c + sc * 0.5, r + sr * 0.5, 0.5, pick.type, pick.opts);
                  } else {
                    push(c + sc * 0.5, r + sr * 0.5, 0.5, null);
                  }
                }
              }
            }
          }
        }
      }

      this.cells = cells;
    }

    setActive(next: boolean): void {
      if (this.active === next) return;
      this.active = next;
      this.updateOrigin();
      const parent = this.canvas.parentElement;
      if (this.reduceMotion) {
        this.reveal = next ? 1 : 0;
        if (next) {
          parent?.classList.add('mosaic-rendering');
          this.renderFrame(0);
        } else {
          this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
          parent?.classList.remove('mosaic-rendering');
        }
        return;
      }
      if (next) {
        parent?.classList.add('mosaic-rendering');
        this.startLoop();
      }
    }

    private startLoop(): void {
      if (this.rafId !== null) return;
      this.lastTs = performance.now();
      const tick = (now: number) => {
        const dt = Math.min((now - this.lastTs) / 1000, 0.05);
        this.lastTs = now;
        this.elapsed += dt;
        const target = this.active ? 1 : 0;
        const speed = this.active ? 1.9 : 2.6;
        this.reveal = this.reveal < target
          ? Math.min(1, this.reveal + dt * speed)
          : Math.max(0, this.reveal - dt * speed);
        this.renderFrame(this.elapsed);
        if (this.active || this.reveal > 0.002) {
          this.rafId = requestAnimationFrame(tick);
        } else {
          this.rafId = null;
          this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
          this.canvas.parentElement?.classList.remove('mosaic-rendering');
        }
      };
      this.rafId = requestAnimationFrame(tick);
    }

    private renderFrame(time: number): void {
      const ctx = this.ctx;
      ctx.save();
      ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
      ctx.clearRect(0, 0, this.width, this.height);
      if (easeOutCubic(this.reveal) <= 0.002) {
        ctx.restore();
        return;
      }

      const waveSpread = 0.52;
      for (const cell of this.cells) {
        const delay = cell.dist * waveSpread;
        const localT = clamp((this.reveal - delay * 0.65) / (1 - delay * 0.65), 0, 1);
        if (localT <= 0.005) continue;
        const alpha = easeOutCubic(localT);
        const scale = lerp(0.62, 1.0, easeOutBack(localT));

        ctx.strokeStyle = `rgba(255,255,255,${(0.08 * alpha).toFixed(3)})`;
        ctx.lineWidth = 1;
        ctx.strokeRect(cell.x + 0.5, cell.y + 0.5, cell.size, cell.size);
        ctx.fillStyle = `rgba(255,255,255,${(0.22 * alpha).toFixed(3)})`;
        ctx.fillRect(cell.x - 0.5, cell.y - 0.5, 2, 2);

        const fn = cell.type ? RENDERERS[cell.type] : undefined;
        if (fn) {
          ctx.save();
          ctx.beginPath();
          ctx.rect(cell.x + 1, cell.y + 1, cell.size - 2, cell.size - 2);
          ctx.clip();
          ctx.translate(cell.cx, cell.cy);
          ctx.scale(scale, scale);
          ctx.globalAlpha = alpha;
          fn(ctx, cell.size, time, cell.opts);
          ctx.restore();
        }
      }
      ctx.restore();
    }
  }

  global.AfMosaicEngine = AfMosaicEngine;
})(window);
