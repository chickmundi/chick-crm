import { FormEvent, useState } from 'react';
import { ApiError, get, getPage, send } from '../api';
import { compact, Field, Panel, useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { Client, CURRENCIES, Deal, formatDate, label, localDate, Project, PROJECT_STATUSES, ProjectType } from '../types';

/** All active projects, with progress and overdue counts. */
export function Projects() {
  const [status, setStatus] = useState('active');
  const [search, setSearch] = useState('');
  const [mine, setMine] = useState(false);
  const [adding, setAdding] = useState(false);
  const query = new URLSearchParams(compact({ status, search, mine: mine ? '1' : '' })).toString();
  const projects = useLoad(() => get<Project[]>(`projects?${query}`), [query]);
  const clients = useLoad(() => (adding ? getPage<Client>('clients?per_page=200').then((p) => p.items) : Promise.resolve([])), [adding]);
  const writable = can('ccrm_projects_write');

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <header className="ccrm-screen__header">
        <h1>Website projects</h1>
        {writable && !adding && <button className="ccrm-button ccrm-button--primary" onClick={() => setAdding(true)}>New project</button>}
      </header>
      {adding && (
        <div className="ccrm-card">
          <NewProjectForm
            clients={clients.data ?? []}
            onCancel={() => setAdding(false)}
            onCreated={(p) => navigate(`/projects/${p.id}`)}
          />
        </div>
      )}
      <div className="ccrm-filters">
        <input type="search" placeholder="Search projects or clients" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search projects" />
        <select value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Status">
          <option value="">All statuses</option>
          {PROJECT_STATUSES.map((s) => <option key={s} value={s}>{label(s)}</option>)}
        </select>
        <label className="ccrm-check"><input type="checkbox" checked={mine} onChange={(e) => setMine(e.target.checked)} /> Managed by me</label>
      </div>
      {projects.error && <p className="ccrm-error" role="alert">{projects.error}</p>}
      {projects.data?.length === 0 && (
        <div className="ccrm-empty">
          <p>No projects match.{writable ? ' Start one with "New project", or from a won deal on the client page.' : ''}</p>
        </div>
      )}
      {projects.data && projects.data.length > 0 && <ProjectTable projects={projects.data} showClient />}
    </section>
  );
}

export function ProjectTable({ projects, showClient }: { projects: Project[]; showClient?: boolean }) {
  const today = localDate();
  return (
    <table className="ccrm-table">
      <thead>
        <tr>
          <th>Project</th>
          {showClient && <th>Client</th>}
          <th>Stage</th>
          <th>Progress</th>
          <th>Due</th>
          <th>Next action</th>
        </tr>
      </thead>
      <tbody>
        {projects.map((p) => (
          <tr key={p.id} className="ccrm-row-link" onClick={() => navigate(`/projects/${p.id}`)}>
            <td>
              <a href={`/app/projects/${p.id}`} onClick={(e) => { e.preventDefault(); navigate(`/projects/${p.id}`); }}>{p.name}</a>
              {p.status !== 'active' && <span className="ccrm-badge">{label(p.status)}</span>}
            </td>
            {showClient && <td>{p.client_name ?? '—'}</td>}
            <td>{p.stages.find((s) => s.key === p.stage_key)?.name ?? '—'}</td>
            <td>
              <Progress pct={p.progress_pct} />
              <span className="ccrm-muted ccrm-small">
                {p.tasks_done ?? 0}/{p.tasks_total ?? 0}
                {(p.tasks_overdue ?? 0) > 0 && <span className="ccrm-error"> · {p.tasks_overdue} overdue</span>}
              </span>
            </td>
            <td className={p.due_date && p.due_date < today && p.status === 'active' ? 'ccrm-error' : ''}>{formatDate(p.due_date)}</td>
            <td className="ccrm-muted">{p.next_action ?? '—'}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

export function Progress({ pct }: { pct: number }) {
  return (
    <div className="ccrm-progress" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label={`${pct}% done`}>
      <div style={{ width: `${pct}%` }} />
    </div>
  );
}

export function NewProjectForm({
  client,
  clients,
  deal,
  onCancel,
  onCreated,
}: {
  client?: Client;
  clients?: Client[];
  deal?: Deal;
  onCancel: () => void;
  onCreated: (p: Project) => void;
}) {
  const types = useLoad(() => get<ProjectType[]>('project-types'), []);
  const [values, setValues] = useState({
    client_id: client?.id ?? '',
    deal_id: deal?.id ?? '',
    type_id: '',
    name: deal?.title ?? (client ? `Website for ${client.display_name}` : ''),
    start_date: localDate(),
    due_date: '',
    budget: deal?.value?.amount ?? '',
    currency: deal?.currency ?? client?.default_currency ?? 'CAD',
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));
  const type = types.data?.find((t) => t.id === values.type_id);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setMessage(null);
    setBusy(true);
    try {
      onCreated(await send<Project>('POST', 'projects', compact(values)));
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setMessage(err.message);
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="ccrm-form ccrm-subform" onSubmit={submit}>
      {message && <p className="ccrm-error" role="alert">{message}</p>}
      {deal && <p className="ccrm-muted">From deal: {deal.title}</p>}
      <div className="ccrm-form__grid">
        {clients && (
          <Field label="Client" error={errors.client_id}>
            <select
              value={values.client_id}
              onChange={(e) => {
                const picked = clients.find((c) => c.id === e.target.value);
                setValues((v) => ({
                  ...v,
                  client_id: e.target.value,
                  currency: picked?.default_currency ?? v.currency,
                  name: v.name || (picked ? `Website for ${picked.display_name}` : ''),
                }));
              }}
            >
              <option value="">Choose a client</option>
              {clients.map((c) => <option key={c.id} value={c.id}>{c.display_name}</option>)}
            </select>
          </Field>
        )}
        <Field label="Project type" error={errors.type_id}>
          <select value={values.type_id} onChange={set('type_id')}>
            <option value="">Blank project (no template)</option>
            {types.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select>
        </Field>
        <Field label="Name" error={errors.name} wide><input value={values.name} onChange={set('name')} /></Field>
        <Field label="Start date" error={errors.start_date}><input type="date" value={values.start_date} onChange={set('start_date')} /></Field>
        <Field label="Due date" error={errors.due_date}><input type="date" value={values.due_date} onChange={set('due_date')} /></Field>
        <Field label="Budget" error={errors.budget}><input inputMode="decimal" placeholder="4500.00" value={values.budget} onChange={set('budget')} /></Field>
        <Field label="Currency" error={errors.currency}>
          <select value={values.currency} onChange={set('currency')}>{CURRENCIES.map((c) => <option key={c}>{c}</option>)}</select>
        </Field>
      </div>
      {type && (
        <p className="ccrm-muted ccrm-small">
          {type.description ? `${type.description} ` : ''}Creates {type.template.stages.length} stages and {type.template.tasks.length} tasks with due dates counted from the start date.
        </p>
      )}
      <div className="ccrm-form__actions">
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary" disabled={busy}>Create project</button>
      </div>
    </form>
  );
}

/** Projects section on the client page, with "Start project" from a won or open deal. */
export function ProjectsPanel({ client, onChange }: { client: Client; onChange: () => void }) {
  const projects = useLoad(() => get<Project[]>(`projects?client_id=${client.id}`), [client.id]);
  const deals = useLoad(() => get<Deal[]>(`deals?client_id=${client.id}`), [client.id]);
  const [adding, setAdding] = useState<{ deal?: Deal } | null>(null);
  const writable = can('ccrm_projects_write') && !client.archived_at;
  if (!can('ccrm_projects_read')) return null;
  const linked = new Set(projects.data?.map((p) => p.deal_id).filter(Boolean));
  const startable = (deals.data ?? []).filter((d) => !linked.has(d.id) && !d.lost_reason);

  return (
    <Panel
      title="Projects"
      actions={writable && !adding ? <button className="ccrm-button" onClick={() => setAdding({})}>Start project</button> : undefined}
    >
      {adding && (
        <>
          {!adding.deal && startable.length > 0 && (
            <div className="ccrm-form__row">
              <span className="ccrm-muted">Start from a deal:</span>
              {startable.map((d) => (
                <button key={d.id} type="button" className="ccrm-link" onClick={() => setAdding({ deal: d })}>{d.title}</button>
              ))}
            </div>
          )}
          <NewProjectForm
            key={adding.deal?.id ?? 'blank'}
            client={client}
            deal={adding.deal}
            onCancel={() => setAdding(null)}
            onCreated={(p) => { onChange(); navigate(`/projects/${p.id}`); }}
          />
        </>
      )}
      {projects.error && <p className="ccrm-error">{projects.error}</p>}
      {projects.data?.length === 0 && !adding && <p className="ccrm-muted">No projects yet.</p>}
      {projects.data && projects.data.length > 0 && <ProjectTable projects={projects.data} />}
    </Panel>
  );
}
