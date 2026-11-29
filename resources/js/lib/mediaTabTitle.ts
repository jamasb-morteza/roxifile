export const tabFrameInterval = 500;

export function mediaTabTitle(filename: string | null): string {
    return filename ? filename + ' · Media Player' : 'Media Player';
}

export function nextTabFrame(frame: number): number {
    return (frame + 1) % 4;
}

export function mediaTabIcon(filename: string | null, playing: boolean, frame: number): string | null {
    if (!filename || !playing) return null;
    return '/media-icons/roxifile-' + Math.max(0, Math.min(3, Math.round(Number.isFinite(frame) ? frame : 0))) + '.png';
}

export function createTabIconController(document: Document) {
    const icon = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (!icon) return { update: (_url: string | null) => {}, restore: () => {} };
    const link: HTMLLinkElement = icon;
    const originalHref = link.getAttribute('href');
    const originalType = link.getAttribute('type');
    let current: string | null = null;
    function restore(): void {
        if (current === null) return;
        if (originalHref === null) link.removeAttribute('href');
        else link.setAttribute('href', originalHref);
        if (originalType === null) link.removeAttribute('type');
        else link.setAttribute('type', originalType);
        current = null;
    }
    return {
        update(url: string | null): void {
            if (url === null) { restore(); return; }
            if (url === current) return;
            link.setAttribute('type', 'image/png');
            link.setAttribute('href', url);
            current = url;
        },
        restore,
    };
}
