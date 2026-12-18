export interface AppConfig {
  restRoot: string;
  nonce: string;
  user: { id: number; name: string; capabilities: string[] };
  logoutUrl: string;
  version: string;
}

/** Reads the JSON block that AppPage.php prints (kept out of inline script so the CSP can forbid it). */
export function readConfig(): AppConfig {
  const el = document.getElementById('ccrm-config');
  if (!el?.textContent) {
    throw new Error('Missing #ccrm-config block.');
  }
  return JSON.parse(el.textContent) as AppConfig;
}

export const config = readConfig();

export function can(capability: string): boolean {
  return config.user.capabilities.includes(capability);
}
