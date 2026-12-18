import { FormEvent, useEffect, useState } from 'react';
import { ApiError, getPage, send } from '../api';
import { can } from '../config';
import { navigate } from '../router';
import { Client, CURRENCIES, LIFECYCLE_STAGES, stageLabel } from '../types';

export function Clients() {
  const [search, setSearch] = useState('');
  const [stage, setStage] = useState('');
  const [clients, setClients] = useState<Client[] | null>(null);
  const [total, setTotal] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const [showForm, setShowForm] = useState(false);

  useEffect(() => {
    const params = new URLSearchParams({ search, per_page: '50' });
    if (stage) params.set('stage', stage);
    const timer = window.setTimeout(() => {
      getPage<Client>(`clients?${params.toString()}`)
        .then((page) => {
          setClients(page.items);
          setTotal(page.total);
          setError(null);
        })
        .catch((e: unknown) => setError(e instanceof Error ? e.message : 'Could not load clients.'));
    }, 200);
    return () => window.clearTimeout(timer);
  }, [search, stage]);

  return (
    <section className="ccrm-screen">
      <header className="ccrm-screen__header">
        <h1>Clients</h1>
        {can('ccrm_clients_write') && (
          <button className="ccrm-button ccrm-button--primary" onClick={() => setShowForm(true)}>
            New client
          </button>
        )}
      </header>

      <div className="ccrm-filters">
        <input
          type="search"
          placeholder="Search by name, email or website"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          aria-label="Search clients"
        />
        <select value={stage} onChange={(e) => setStage(e.target.value)} aria-label="Filter by stage">
          <option value="">All stages</option>
          {LIFECYCLE_STAGES.map((s) => (
            <option key={s} value={s}>{stageLabel(s)}</option>
          ))}
        </select>
      </div>

      {showForm && (
        <NewClientForm
          onCancel={() => setShowForm(false)}
          onCreated={(id) => navigate(`/clients/${id}`)}
        />
      )}

      {error && <p className="ccrm-error" role="alert">{error}</p>}
      {clients === null && !error && <p className="ccrm-muted">Loading…</p>}
      {clients?.length === 0 && (
        <div className="ccrm-empty">
          <p>{search || stage ? 'No clients match these filters.' : 'No clients yet.'}</p>
        </div>
      )}
      {clients && clients.length > 0 && (
        <>
          <table className="ccrm-table">
            <thead>
              <tr>
                <th>Name</th>
                <th>Stage</th>
                <th>Website</th>
                <th>Email</th>
                <th>Location</th>
                <th>Currency</th>
              </tr>
            </thead>
            <tbody>
              {clients.map((c) => (
                <tr key={c.id} className="ccrm-row-link" onClick={() => navigate(`/clients/${c.id}`)}>
                  <td>
                    <a href={`/app/clients/${c.id}`} onClick={(e) => { e.preventDefault(); navigate(`/clients/${c.id}`); }}>
                      {c.display_name}
                    </a>
                  </td>
                  <td><span className={`ccrm-stage ccrm-stage--${c.lifecycle_stage}`}>{stageLabel(c.lifecycle_stage)}</span></td>
                  <td>{c.website_url ? <a href={c.website_url} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()}>{hostOf(c.website_url)}</a> : '—'}</td>
                  <td>{c.email ?? '—'}</td>
                  <td>{[c.city, c.region, c.country].filter(Boolean).join(', ') || '—'}</td>
                  <td>{c.default_currency}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <p className="ccrm-muted">{total} client{total === 1 ? '' : 's'}</p>
        </>
      )}
    </section>
  );
}

function NewClientForm({ onCancel, onCreated }: { onCancel: () => void; onCreated: (id: string) => void }) {
  const [fields, setFields] = useState({
    display_name: '',
    website_url: '',
    email: '',
    phone: '',
    city: '',
    country: 'CA',
    preferred_language: 'en',
    default_currency: 'CAD',
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const set = (name: keyof typeof fields) => (e: { target: { value: string } }) =>
    setFields((f) => ({ ...f, [name]: e.target.value }));

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    setMessage(null);
    // Send only the fields that were filled in.
    const body = Object.fromEntries(Object.entries(fields).filter(([, v]) => v.trim() !== ''));
    try {
      const created = await send<Client>('POST', 'clients', body);
      onCreated(created.id);
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setMessage(err.message);
      } else {
        setMessage('Could not save the client.');
      }
    } finally {
      setSaving(false);
    }
  }

  const field = (name: keyof typeof fields, label: string, type = 'text') => (
    <label className="ccrm-field">
      <span>{label}</span>
      <input type={type} value={fields[name]} onChange={set(name)} aria-invalid={!!errors[name]} />
      {errors[name] && <small className="ccrm-error">{errors[name]}</small>}
    </label>
  );

  return (
    <form className="ccrm-card ccrm-form" onSubmit={submit}>
      <h2>New client</h2>
      {message && <p className="ccrm-error" role="alert">{message}</p>}
      <div className="ccrm-form__grid">
        {field('display_name', 'Business name')}
        {field('website_url', 'Website')}
        {field('email', 'Email', 'email')}
        {field('phone', 'Phone', 'tel')}
        {field('city', 'City')}
        {field('country', 'Country (2 letters)')}
        <label className="ccrm-field">
          <span>Language</span>
          <select value={fields.preferred_language} onChange={set('preferred_language')}>
            <option value="en">English</option>
            <option value="fr">Français</option>
          </select>
        </label>
        <label className="ccrm-field">
          <span>Currency</span>
          <select value={fields.default_currency} onChange={set('default_currency')}>
            {CURRENCIES.map((c) => <option key={c} value={c}>{c}</option>)}
          </select>
        </label>
      </div>
      <div className="ccrm-form__actions">
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary" disabled={saving}>
          {saving ? 'Saving…' : 'Create client'}
        </button>
      </div>
    </form>
  );
}

function hostOf(url: string): string {
  try {
    return new URL(url).hostname.replace(/^www\./, '');
  } catch {
    return url;
  }
}
