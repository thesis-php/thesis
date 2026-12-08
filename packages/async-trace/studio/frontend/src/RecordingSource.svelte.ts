import { Recording } from './recording';
import { canWatch, chooseHandle, readAppend, type FileHandle } from './source';
import { recentFile, type Recent } from './recent';

export class RecordingSource {
  fileName = $state('');
  sourceLabel = $state('Local recording');
  watching = $state(false);
  live = $state(false);
  message = $state('');
  recent = $state.raw<Recent>();
  private generation = 0;
  private request = 0;
  private picker?: Promise<FileHandle>;
  private stream?: EventSource;
  private timer?: ReturnType<typeof setTimeout>;

  constructor(private readonly publish: (recording: Recording, reset: boolean) => void) {}

  async canRestore() {
    try { await this.picker; }
    catch { /* Cancelling the picker leaves the previous source available. */ }
    return this.request === 0;
  }

  private async remember(value: Recent, token: number) {
    try {
      await recentFile(value);
      if (token === this.generation) this.recent = value;
    } catch {
      if (token === this.generation) this.message = 'Opened, but the browser could not save the recent file.';
    }
  }

  async reopen(value: Recent) {
    if (value.kind === 'snapshot') {
      await this.openFile(new File([value.contents], value.name), false);
      return;
    }
    const request = ++this.request;
    try {
      const permission = await value.handle.requestPermission({ mode: 'read' });
      if (request !== this.request) return;
      if (permission !== 'granted') {
        this.message = 'Read access is required to resume watching this file.';
        return;
      }
      await this.watchFile(value.handle);
    } catch (error) {
      if (request === this.request) this.message = String(error);
    }
  }

  stopWatch() {
    this.request++;
    this.closeReader();
  }

  private closeReader() {
    this.sourceLabel = 'Watch stopped';
    this.stream?.close();
    this.stream = undefined;
    clearTimeout(this.timer);
    this.generation++;
    this.watching = false;
    this.live = false;
  }

  async openFile(file: File, save = true) {
    const request = ++this.request;
    try {
      const next = new Recording();
      const contents = await file.text();
      next.append(contents);
      if (!next.startedAt) throw Error('Empty recording');
      if (request !== this.request) return;
      this.closeReader();
      const token = this.generation;
      this.publish(next, true);
      this.fileName = file.name;
      this.sourceLabel = 'Local recording';
      this.message = '';
      if (save) await this.remember({ kind: 'snapshot', name: file.name, contents: new Blob([contents]) }, token);
    } catch (error) {
      if (request === this.request) this.message = String(error);
    }
  }

  watchServer() {
    this.stopWatch();
    const source = new EventSource('/events');
    this.stream = source;
    this.watching = this.live = true;
    this.fileName = 'Trace';
    this.sourceLabel = 'Connecting';
    let next = new Recording();
    source.addEventListener('recording', event => {
      if (this.stream !== source) return;
      this.fileName = JSON.parse(event.data);
      next = new Recording();
      this.publish(next, true);
      this.sourceLabel = 'Watching file';
      this.message = '';
    });
    source.onmessage = event => {
      if (this.stream !== source) return;
      try {
        next.append(JSON.parse(event.data));
        this.publish(next, false);
      } catch (error) {
        this.closeReader();
        this.message = String(error);
      }
    };
    source.onerror = () => { if (this.stream === source) this.sourceLabel = 'Reconnecting'; };
  }

  async watchFile(previous?: FileHandle) {
    if (!canWatch) return;
    const request = this.request;
    let handle: FileHandle;
    try {
      handle = previous ?? await (this.picker = chooseHandle());
      if (request !== this.request) return;
    } catch (error) {
      if (request === this.request && !(error instanceof DOMException && error.name === 'AbortError')) this.message = String(error);
      return;
    } finally {
      this.picker = undefined;
    }
    this.request++;
    this.closeReader();
    const token = this.generation;
    let offset = 0;
    let size = -1;
    let modified = -1;
    let next = new Recording();
    this.watching = this.live = true;
    this.fileName = handle.name;
    this.sourceLabel = 'Watching file';
    this.message = '';
    this.publish(next, true);
    let firstRead = true;
    const poll = async () => {
      try {
        const file = await handle.getFile();
        if (token !== this.generation) return;
        const reset = file.size < size || (file.size === size && modified !== file.lastModified);
        if (reset || file.size !== size) {
          const chunk = await readAppend(file, reset ? 0 : offset);
          if (token !== this.generation) return;
          if (reset) next = new Recording();
          next.append(chunk.text);
          if (reset || chunk.text) this.publish(next, reset);
          offset = chunk.offset;
          size = file.size;
          modified = file.lastModified;
        }
        if (firstRead) {
          firstRead = false;
          if (!previous) await this.remember({ kind: 'watch', name: handle.name, handle }, token);
        }
        if (token === this.generation) this.timer = setTimeout(poll, 500);
      } catch (error) {
        if (token !== this.generation) return;
        this.closeReader();
        this.message = String(error);
      }
    };
    await poll();
  }
}
