import type { FileHandle } from './source';

export type Recent = { kind: 'snapshot'; name: string; contents: Blob }
  | { kind: 'watch'; name: string; handle: FileHandle };

const databaseName = 'thesis-async-trace-viewer';

export function clearRecentFiles(): Promise<void> {
  return new Promise((resolve, reject) => {
    const request = indexedDB.deleteDatabase(databaseName);
    request.onsuccess = () => resolve();
    request.onerror = () => reject(request.error);
  });
}

function connect(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open(databaseName, 1);
    request.onupgradeneeded = () => request.result.createObjectStore('recordings');
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

// Resolve after commit so a reload can immediately read the new selection.
export async function recentFile(value?: Recent): Promise<Recent | undefined> {
  const db = await connect();
  try {
    return await new Promise<Recent | undefined>((resolve, reject) => {
      const transaction = db.transaction('recordings', value ? 'readwrite' : 'readonly');
      const store = transaction.objectStore('recordings');
      const request = value ? store.put(value, 'last') : store.get('last');
      transaction.oncomplete = () => resolve(value ?? request.result);
      transaction.onabort = () => reject(transaction.error);
    });
  } finally {
    db.close();
  }
}
