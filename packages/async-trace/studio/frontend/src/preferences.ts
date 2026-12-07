export function readToggle(key: string, fallback: boolean) {
  try {
    const value = localStorage.getItem(key);
    return value === null ? fallback : value === 'true';
  } catch { return fallback; }
}
export function savePreference(key: string, value: boolean | number, fallback: boolean | number) {
  try {
    if (value === fallback) localStorage.removeItem(key);
    else localStorage.setItem(key, String(value));
  }
  catch { /* Settings still apply when storage is unavailable. */ }
}
