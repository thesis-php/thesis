// Read only complete lines. A writer can split a UTF-8 character between two writes.
export async function readAppend(file: File, offset: number) {
  const bytes = new Uint8Array(await file.slice(offset).arrayBuffer());
  const length = bytes.lastIndexOf(10) + 1;
  return { text: new TextDecoder().decode(bytes.subarray(0, length)), offset: offset + length };
}

export type FileHandle = {
  name: string;
  getFile(): Promise<File>;
  queryPermission(options: { mode: 'read' }): Promise<PermissionState>;
  requestPermission(options: { mode: 'read' }): Promise<PermissionState>;
};
const browser = globalThis as typeof globalThis & {
  showOpenFilePicker?: (options: { multiple: boolean }) => Promise<FileHandle[]>
};
export const canWatch = typeof browser.showOpenFilePicker === 'function';
export async function chooseHandle() {
  const [handle] = await browser.showOpenFilePicker!({ multiple: false });
  return handle;
}
