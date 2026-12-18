import { useEffect, useState } from 'react';

const BASE = '/app';

/** Current path inside the app, e.g. "/clients". */
export function usePath(): string {
  const [path, setPath] = useState(current());
  useEffect(() => {
    const onChange = () => setPath(current());
    window.addEventListener('popstate', onChange);
    window.addEventListener('ccrm:navigate', onChange);
    return () => {
      window.removeEventListener('popstate', onChange);
      window.removeEventListener('ccrm:navigate', onChange);
    };
  }, []);
  return path;
}

export function navigate(to: string): void {
  window.history.pushState({}, '', BASE + to);
  window.dispatchEvent(new Event('ccrm:navigate'));
}

function current(): string {
  const p = window.location.pathname;
  const i = p.indexOf(BASE);
  const rest = i >= 0 ? p.slice(i + BASE.length) : p;
  return rest === '' || rest === '/' ? '/' : rest.replace(/\/$/, '');
}
