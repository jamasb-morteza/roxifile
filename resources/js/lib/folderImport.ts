export type FolderImportPlan = {
    paths: string[];
    files: { file: File; directory: string | null }[];
};

const limit = 500;

function validateSegment(name: string): void {
    if (!name || name.trim() !== name || name === '.' || name === '..' ||
        /[\/\\\x00-\x1f\x7f]/u.test(name) || [...name].length > 128) {
        throw new Error('Invalid folder name');
    }
}

function addPath(paths: Set<string>, path: string): void {
    const segments = path.split('/');
    if (segments.length > 16 || [...path].length > 255) throw new Error('Folder path too long');
    let prefix = '';
    for (const segment of segments) {
        validateSegment(segment);
        prefix = prefix ? prefix + '/' + segment : segment;
        paths.add(prefix);
        if (paths.size > limit) throw new Error('Too many folders');
    }
}

export function folderPlanFromFiles(files: File[]): FolderImportPlan {
    const paths = new Set<string>();
    if (!files.length || files.length > limit) throw new Error('Invalid file count');
    const result = files.map(file => {
        const segments = file.webkitRelativePath.split('/');
        if (segments.length < 2 || segments.pop() !== file.name) throw new Error('Invalid relative path');
        const directory = segments.join('/');
        addPath(paths, directory);
        return { file, directory };
    });
    return { paths: [...paths], files: result };
}

export async function folderPlanFromEntries(entries: FileSystemEntry[], signal: AbortSignal): Promise<FolderImportPlan> {
    const paths = new Set<string>();
    const files: FolderImportPlan['files'] = [];
    async function walk(entry: FileSystemEntry, parent: string | null): Promise<void> {
        signal.throwIfAborted();
        if (entry.isFile) {
            if (files.length >= limit) throw new Error('Too many files');
            const file = await new Promise<File>((resolve, reject) => (entry as FileSystemFileEntry).file(resolve, reject));
            signal.throwIfAborted();
            if (file.name !== entry.name) throw new Error('File changed');
            files.push({file, directory: parent});
            return;
        }
        if (!entry.isDirectory) throw new Error('Unsupported entry');
        validateSegment(entry.name);
        const path = parent ? parent + '/' + entry.name : entry.name;
        addPath(paths, path);
        const reader = (entry as FileSystemDirectoryEntry).createReader();
        while (true) {
            signal.throwIfAborted();
            const batch = await new Promise<FileSystemEntry[]>((resolve, reject) => reader.readEntries(resolve, reject));
            if (!batch.length) break;
            for (const child of batch) await walk(child, path);
        }
    }
    for (const entry of entries) await walk(entry, null);
    return {paths: [...paths], files};
}
