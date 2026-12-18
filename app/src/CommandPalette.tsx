import { useEffect, useMemo, useRef, useState } from 'react';
import { can } from './config';
import { NAV } from './nav';
import { navigate } from './router';

/** Cmd/Ctrl+K: jump to any section. Search across records arrives with each module. */
export function CommandPalette() {
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');
  const [index, setIndex] = useState(0);
  const input = useRef<HTMLInputElement>(null);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        setOpen((o) => !o);
      } else if (e.key === 'Escape') {
        setOpen(false);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  useEffect(() => {
    if (open) {
      setQuery('');
      setIndex(0);
      input.current?.focus();
    }
  }, [open]);

  const results = useMemo(
    () => NAV.filter((n) => can(n.capability) && n.label.toLowerCase().includes(query.toLowerCase())),
    [query]
  );

  if (!open) return null;

  const go = (path: string) => {
    navigate(path);
    setOpen(false);
  };

  return (
    <div className="ccrm-palette" role="dialog" aria-modal="true" aria-label="Go to" onClick={() => setOpen(false)}>
      <div className="ccrm-palette__panel" onClick={(e) => e.stopPropagation()}>
        <input
          ref={input}
          value={query}
          placeholder="Go to…"
          onChange={(e) => {
            setQuery(e.target.value);
            setIndex(0);
          }}
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown') setIndex((i) => Math.min(i + 1, results.length - 1));
            if (e.key === 'ArrowUp') setIndex((i) => Math.max(i - 1, 0));
            if (e.key === 'Enter' && results[index]) go(results[index].path);
          }}
        />
        <ul>
          {results.map((r, i) => (
            <li key={r.path}>
              <button className={i === index ? 'is-active' : ''} onClick={() => go(r.path)}>
                {r.label}
              </button>
            </li>
          ))}
        </ul>
      </div>
    </div>
  );
}
