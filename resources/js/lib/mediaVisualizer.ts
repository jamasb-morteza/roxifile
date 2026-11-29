export const visualizerModes = ['spectrum', 'wave', 'orbit'] as const;
export type VisualizerMode = (typeof visualizerModes)[number];

export const visualizerPreference = 'roxifile.media-visualizer';
export const defaultVisualizerMode: VisualizerMode = 'wave';

export function readVisualizerMode(storage: Pick<Storage, 'getItem'>): VisualizerMode {
    try {
        const value = storage.getItem(visualizerPreference);
        return visualizerModes.find(mode => mode === value) ?? defaultVisualizerMode;
    } catch {
        return defaultVisualizerMode;
    }
}

export function saveVisualizerMode(storage: Pick<Storage, 'setItem'>, mode: VisualizerMode): void {
    storage.setItem(visualizerPreference, mode);
}

export function spectrumBands(data: Uint8Array, sampleRate: number, count: number): number[] {
    if (!data.length || count <= 0 || sampleRate <= 0) return [];
    const nyquist = sampleRate / 2;
    const low = Math.min(45, nyquist / 2);
    const high = Math.min(16000, nyquist);
    return Array.from({ length: count }, (_, i) => {
        const start = Math.min(data.length - 1, Math.floor(low * (high / low) ** (i / count) / nyquist * data.length));
        const end = Math.min(data.length, Math.max(start + 1, Math.ceil(low * (high / low) ** ((i + 1) / count) / nyquist * data.length)));
        let sum = 0;
        for (let j = start; j < end; j++) sum += (data[j] / 255) ** 2;
        return Math.sqrt(sum / (end - start));
    });
}

export function smoothBands(previous: number[], next: number[]): number[] {
    return next.map((value, i) => {
        const old = previous[i] ?? 0;
        return old + (value - old) * (value > old ? 0.55 : 0.13);
    });
}

export function paintVisualizer(canvas: HTMLCanvasElement, mode: VisualizerMode, bands: number[], samples: Float32Array, accent: string, active: boolean): void {
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    const w = canvas.clientWidth, h = canvas.clientHeight;
    if (!w || !h) return;
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const width = Math.round(w * dpr), height = Math.round(h * dpr);
    if (canvas.width !== width || canvas.height !== height) {
        canvas.width = width;
        canvas.height = height;
    }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, w, h);
    const mid = h / 2;
    const energy = active && bands.length ? bands.slice(0, 12).reduce((a, b) => a + b, 0) / Math.min(12, bands.length) : 0;
    const glow = ctx.createRadialGradient(w / 2, mid, 0, w / 2, mid, Math.max(w / 2, h));
    glow.addColorStop(0, 'rgba(99,102,241,' + (0.13 + energy * 0.2) + ')');
    glow.addColorStop(1, 'rgba(5,8,24,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, w, h);
    ctx.strokeStyle = 'rgba(255,255,255,0.045)';
    ctx.lineWidth = 1;
    for (let x = 0; x < w; x += 24) {
        ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, h); ctx.stroke();
    }
    const gradient = ctx.createLinearGradient(0, 0, w, h);
    gradient.addColorStop(0, '#38bdf8');
    gradient.addColorStop(0.48, accent);
    gradient.addColorStop(1, '#c084fc');
    ctx.strokeStyle = gradient;
    ctx.fillStyle = gradient;
    ctx.shadowColor = accent;
    ctx.shadowBlur = active ? 10 : 0;
    if (mode === 'orbit') {
        const radius = Math.min(h * 0.25, w * 0.12);
        const cx = w / 2;
        const count = bands.length || 64;
        ctx.lineWidth = Math.max(1, Math.min(3, radius * 0.09));
        ctx.lineCap = 'round';
        for (let i = 0; i < count; i++) {
            const angle = i / count * Math.PI * 2 - Math.PI / 2;
            const length = 2 + (active ? (bands[i] ?? 0) * h * 0.19 : 0);
            ctx.beginPath();
            ctx.moveTo(cx + Math.cos(angle) * radius, mid + Math.sin(angle) * radius);
            ctx.lineTo(cx + Math.cos(angle) * (radius + length), mid + Math.sin(angle) * (radius + length));
            ctx.stroke();
        }
        ctx.globalAlpha = 0.4;
        ctx.beginPath(); ctx.arc(cx, mid, radius * 0.72, 0, Math.PI * 2); ctx.stroke();
    } else if (mode === 'wave') {
        ctx.lineWidth = 1.8;
        for (let layer = 0; layer < 3; layer++) {
            ctx.globalAlpha = 1 - layer * 0.28;
            ctx.beginPath();
            const count = Math.min(256, Math.max(2, samples.length));
            for (let i = 0; i < count; i++) {
                const sample = active ? samples[Math.floor(i / count * samples.length)] ?? 0 : 0;
                const y = mid + sample * h * (0.42 - layer * 0.12);
                if (i === 0) ctx.moveTo(0, y);
                else ctx.lineTo(i / (count - 1) * w, y);
            }
            ctx.stroke();
        }
    } else {
        const count = bands.length || 64;
        const spacing = w / count;
        for (let i = 0; i < count; i++) {
            const level = active ? bands[i] ?? 0 : 0;
            const amplitude = Math.max(2, Math.min(1, level * 1.15) * h * 0.78);
            const bw = Math.max(1, spacing * 0.66);
            ctx.globalAlpha = 0.9;
            ctx.beginPath();
            ctx.roundRect(i * spacing + (spacing - bw) / 2, mid - amplitude / 2, bw, amplitude, Math.min(bw / 2, amplitude / 2));
            ctx.fill();
            ctx.globalAlpha = 0.18;
            ctx.fillRect(i * spacing + (spacing - bw) / 2, mid + amplitude / 2 + 2, bw, Math.min(amplitude * 0.15, h * 0.08));
        }
    }
    ctx.globalAlpha = 1;
    ctx.shadowBlur = 0;
}
