import { DragEvent, FormEvent, useEffect, useMemo, useState } from 'react';
import { ApiError, get, send } from '../api';
import { compact, Field, Panel, useLoad } from '../components';
import { can, config } from '../config';
import { navigate } from '../router';
import { loadTeam } from '../team';
import {
  CURRENCIES,
  formatDate,
  formatMoney,
  label,
  localDate,
  PRIORITIES,
  Project,
  PROJECT_STATUSES,
  Task,
  TASK_STATUSES,
  TaskStatus,
  TeamMember,
} from '../types';
import { TimelinePanel } from './ClientDetail';
import { Progress } from './Projects';

type View = 'board' | 'list' | 'calendar';

export function ProjectDetail({ id }: { id: string }) {
  const project = useLoad(() => get<Project>(`projects/${id}`), [id]);
  const tasks = useLoad(() => get<Task[]>(`projects/${id}/tasks`), [id]);
  const [team, setTeam] = useState<TeamMember[]>([]);
  const [view, setView] = useState<View>('board');
  const [editing, setEditing] = useState<Task | 'new' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tick, setTick] = useState(0);

  useEffect(() => { void loadTeam().then(setTeam); }, []);

  if (project.error) {
    return (
      <section className="ccrm-screen">
        <BackLink />
        <p className="ccrm-error" role="alert">{project.error}</p>
      </section>
    );
  }
  if (!project.data) return <p className="ccrm-muted">Loading…</p>;
  const p = project.data;
  const writable = can('ccrm_projects_write');

  function refresh() {
    tasks.reload();
    project.reload();
    setTick((t) => t + 1);
  }

  async function act(run: () => Promise<unknown>) {
    setError(null);
    try {
      await run();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Something went wrong.');
    }
    refresh();
  }

  const stageName = (key: string | null) => p.stages.find((s) => s.key === key)?.name ?? (key ? label(key) : 'No stage');

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <BackLink />
      <header className="ccrm-screen__header">
        <div>
          <h1>{p.name}</h1>
          <p className="ccrm-muted">
            <a href={`/app/clients/${p.client_id}`} onClick={(e) => { e.preventDefault(); navigate(`/clients/${p.client_id}`); }}>
              {p.client_name ?? 'Client'}
            </a>
            {' · '}Due {formatDate(p.due_date)}
            {p.budget && <> · Budget {formatMoney(p.budget)}</>}
          </p>
        </div>
        <label className="ccrm-stage-picker">
          <span className="ccrm-muted">Status</span>
          <select
            value={p.status}
            disabled={!writable}
            onChange={(e) => void act(() => send('PATCH', `projects/${id}`, { status: e.target.value }))}
          >
            {PROJECT_STATUSES.map((s) => <option key={s} value={s}>{label(s)}</option>)}
          </select>
        </label>
      </header>

      {p.stages.length > 0 && (
        <ol className="ccrm-stages" aria-label="Workflow stages">
          {p.stages.map((s, i) => {
            const current = p.stages.findIndex((x) => x.key === p.stage_key);
            return (
              <li key={s.key} className={i < current ? 'is-done' : i === current ? 'is-current' : ''}>{s.name}</li>
            );
          })}
        </ol>
      )}
      <div className="ccrm-progress-row">
        <Progress pct={p.progress_pct} />
        <span className="ccrm-muted">{p.progress_pct}% done{p.next_action ? ` · Next: ${p.next_action}` : ''}</span>
      </div>
      {error && <p className="ccrm-error" role="alert">{error}</p>}

      <div className="ccrm-columns">
        <div className="ccrm-columns__main">
          <Panel
            title="Tasks"
            actions={
              <div className="ccrm-tabs">
                {(['board', 'list', 'calendar'] as View[]).map((v) => (
                  <button key={v} className={`ccrm-tab${view === v ? ' is-active' : ''}`} onClick={() => setView(v)}>{label(v)}</button>
                ))}
                {writable && <button className="ccrm-button" onClick={() => setEditing('new')}>Add task</button>}
              </div>
            }
          >
            {editing && (
              <TaskForm
                key={editing === 'new' ? 'new' : editing.id}
                project={p}
                task={editing === 'new' ? undefined : editing}
                team={team}
                onCancel={() => setEditing(null)}
                onSaved={() => { setEditing(null); refresh(); }}
                onArchive={editing !== 'new' ? () => { setEditing(null); void act(() => send('DELETE', `tasks/${editing.id}`)); } : undefined}
              />
            )}
            {tasks.error && <p className="ccrm-error">{tasks.error}</p>}
            {tasks.data && tasks.data.length === 0 && !editing && <p className="ccrm-muted">No tasks yet.</p>}
            {tasks.data && tasks.data.length > 0 && (
              view === 'board' ? (
                <TaskBoard tasks={tasks.data} writable={writable} team={team} onOpen={setEditing}
                  onMove={(t, status, position) => void act(() => send('POST', `tasks/${t.id}/move`, { status, position }))} />
              ) : view === 'list' ? (
                <TaskList tasks={tasks.data} stageName={stageName} stages={p.stages.map((s) => s.key)} writable={writable} team={team} onOpen={setEditing}
                  onToggle={(t) => void act(() => send('POST', `tasks/${t.id}/move`, { status: t.status === 'done' ? 'todo' : 'done' }))} />
              ) : (
                <TaskCalendar tasks={tasks.data} onOpen={setEditing} />
              )
            )}
          </Panel>
          <TimelinePanel subjectPath={`projects/${id}`} writable={writable} tick={tick} />
        </div>
        <div className="ccrm-columns__side">
          <ProjectDetailsPanel key={JSON.stringify(p)} project={p} team={team} writable={writable} onSaved={refresh} />
        </div>
      </div>
    </section>
  );
}

function BackLink() {
  return (
    <a href="/app/projects" className="ccrm-back" onClick={(e) => { e.preventDefault(); navigate('/projects'); }}>
      ← Projects
    </a>
  );
}

function memberName(team: TeamMember[], id: number | null): string | null {
  if (id === null) return null;
  return team.find((m) => m.id === id)?.name ?? `User ${id}`;
}

function TaskMeta({ task, team }: { task: Task; team: TeamMember[] }) {
  const overdue = task.due_date && task.status !== 'done' && task.due_date < localDate();
  return (
    <div className="ccrm-deal__meta">
      {task.due_date && <span className={overdue ? 'ccrm-error' : ''}>{formatDate(task.due_date)}</span>}
      {task.assignee_id !== null && <span>{task.assignee_id === config.user.id ? 'Me' : memberName(team, task.assignee_id)}</span>}
      {task.priority !== 'normal' && <span className={`ccrm-priority ccrm-priority--${task.priority}`}>{label(task.priority)}</span>}
    </div>
  );
}

function TaskBoard({
  tasks, writable, team, onOpen, onMove,
}: {
  tasks: Task[];
  writable: boolean;
  team: TeamMember[];
  onOpen: (t: Task) => void;
  onMove: (t: Task, status: TaskStatus, position: number) => void;
}) {
  const [dragId, setDragId] = useState<string | null>(null);
  const byStatus = useMemo(() => {
    const map = new Map<string, Task[]>();
    for (const t of tasks) map.set(t.status, [...(map.get(t.status) ?? []), t]);
    for (const list of map.values()) list.sort((a, b) => a.position - b.position);
    return map;
  }, [tasks]);

  function drop(e: DragEvent, status: TaskStatus, position: number) {
    e.preventDefault();
    e.stopPropagation();
    const task = tasks.find((t) => t.id === dragId);
    setDragId(null);
    if (task) onMove(task, status, position);
  }

  return (
    <div className="ccrm-board ccrm-board--tasks">
      {TASK_STATUSES.map((s) => {
        const list = byStatus.get(s.key) ?? [];
        return (
          <div key={s.key} className={`ccrm-board__column${s.key === 'done' ? ' ccrm-board__column--won' : ''}`}
            onDragOver={(e) => writable && e.preventDefault()} onDrop={(e) => drop(e, s.key, list.length)}>
            <header><strong>{s.name}</strong> <span className="ccrm-muted">{list.length}</span></header>
            {list.map((t, i) => (
              <article key={t.id} className={`ccrm-deal${dragId === t.id ? ' is-dragging' : ''}`} draggable={writable}
                onDragStart={(e) => { setDragId(t.id); e.dataTransfer.effectAllowed = 'move'; }}
                onDragEnd={() => setDragId(null)}
                onDragOver={(e) => writable && e.preventDefault()}
                onDrop={(e) => drop(e, s.key, i)}>
                <button className="ccrm-link ccrm-deal__title" onClick={() => onOpen(t)}>{t.title}</button>
                <TaskMeta task={t} team={team} />
                {writable && (
                  <select className="ccrm-deal__move" aria-label="Move to" value={t.status}
                    onChange={(e) => onMove(t, e.target.value as TaskStatus, Number.MAX_SAFE_INTEGER)}>
                    {TASK_STATUSES.map((x) => <option key={x.key} value={x.key}>{x.name}</option>)}
                  </select>
                )}
              </article>
            ))}
          </div>
        );
      })}
    </div>
  );
}

function TaskList({
  tasks, stages, stageName, writable, team, onOpen, onToggle,
}: {
  tasks: Task[];
  stages: string[];
  stageName: (key: string | null) => string;
  writable: boolean;
  team: TeamMember[];
  onOpen: (t: Task) => void;
  onToggle: (t: Task) => void;
}) {
  const groups = new Map<string, Task[]>();
  for (const key of stages) groups.set(key, []);
  for (const t of tasks) {
    const key = t.stage_key ?? '';
    groups.set(key, [...(groups.get(key) ?? []), t]);
  }
  return (
    <div>
      {[...groups.entries()].filter(([, list]) => list.length > 0).map(([key, list]) => (
        <div key={key} className="ccrm-task-group">
          <h3>{stageName(key || null)} <span className="ccrm-muted ccrm-small">{list.filter((t) => t.status === 'done').length}/{list.length}</span></h3>
          <ul className="ccrm-list">
            {list.map((t) => <TaskRow key={t.id} task={t} team={team} writable={writable} onOpen={onOpen} onToggle={onToggle} />)}
          </ul>
        </div>
      ))}
    </div>
  );
}

export function TaskRow({
  task, team, writable, onOpen, onToggle, context,
}: {
  task: Task;
  team: TeamMember[];
  writable: boolean;
  onOpen?: (t: Task) => void;
  onToggle: (t: Task) => void;
  context?: boolean;
}) {
  return (
    <li className={`ccrm-list__item ccrm-task${task.status === 'done' ? ' is-done' : ''}`}>
      <label className="ccrm-check">
        <input type="checkbox" checked={task.status === 'done'} disabled={!writable} onChange={() => onToggle(task)} aria-label={`Mark "${task.title}" done`} />
      </label>
      <div className="ccrm-grow">
        {onOpen ? <button className="ccrm-link" onClick={() => onOpen(task)}>{task.title}</button> : (
          <a href={`/app/projects/${task.project_id}`} onClick={(e) => { e.preventDefault(); navigate(`/projects/${task.project_id}`); }}>{task.title}</a>
        )}
        {task.status !== 'todo' && task.status !== 'done' && <span className="ccrm-badge">{label(task.status)}</span>}
        {context && <div className="ccrm-muted ccrm-small">{[task.project_name, task.client_name].filter(Boolean).join(' · ')}</div>}
      </div>
      <TaskMeta task={task} team={team} />
    </li>
  );
}

function TaskCalendar({ tasks, onOpen }: { tasks: Task[]; onOpen: (t: Task) => void }) {
  const today = localDate();
  const [month, setMonth] = useState(() => today.slice(0, 7));
  const [y, m] = month.split('-').map(Number) as [number, number];
  const first = new Date(y, m - 1, 1);
  const daysInMonth = new Date(y, m, 0).getDate();
  const lead = (first.getDay() + 6) % 7; // weeks start on Monday
  const byDay = new Map<string, Task[]>();
  for (const t of tasks) if (t.due_date?.startsWith(month)) byDay.set(t.due_date, [...(byDay.get(t.due_date) ?? []), t]);
  const undated = tasks.filter((t) => !t.due_date && t.status !== 'done').length;
  const shift = (n: number) => {
    const d = new Date(y, m - 1 + n, 1);
    setMonth(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`);
  };
  const cells: (string | null)[] = [
    ...Array<null>(lead).fill(null),
    ...Array.from({ length: daysInMonth }, (_, i) => `${month}-${String(i + 1).padStart(2, '0')}`),
  ];

  return (
    <div className="ccrm-calendar">
      <div className="ccrm-form__row">
        <button className="ccrm-button" onClick={() => shift(-1)} aria-label="Previous month">‹</button>
        <strong className="ccrm-grow">{first.toLocaleDateString('en-CA', { month: 'long', year: 'numeric' })}</strong>
        <button className="ccrm-button" onClick={() => setMonth(today.slice(0, 7))}>Today</button>
        <button className="ccrm-button" onClick={() => shift(1)} aria-label="Next month">›</button>
      </div>
      <div className="ccrm-calendar__grid">
        {['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d) => <div key={d} className="ccrm-calendar__head">{d}</div>)}
        {cells.map((day, i) => (
          <div key={day ?? `pad-${i}`} className={`ccrm-calendar__day${day === today ? ' is-today' : ''}${day ? '' : ' is-empty'}`}>
            {day && <span className="ccrm-muted ccrm-small">{Number(day.slice(8))}</span>}
            {day && byDay.get(day)?.map((t) => (
              <button key={t.id} className={`ccrm-calendar__task${t.status === 'done' ? ' is-done' : ''}`} onClick={() => onOpen(t)} title={t.title}>
                {t.title}
              </button>
            ))}
          </div>
        ))}
      </div>
      {undated > 0 && <p className="ccrm-muted ccrm-small">{undated} open task{undated === 1 ? '' : 's'} with no due date (see the list view).</p>}
    </div>
  );
}

function TaskForm({
  project, task, team, onCancel, onSaved, onArchive,
}: {
  project: Project;
  task?: Task;
  team: TeamMember[];
  onCancel: () => void;
  onSaved: () => void;
  onArchive?: () => void;
}) {
  const [values, setValues] = useState({
    title: task?.title ?? '',
    description: task?.description ?? '',
    stage_key: task?.stage_key ?? project.stage_key ?? '',
    status: task?.status ?? 'todo',
    priority: task?.priority ?? 'normal',
    assignee_id: String(task ? (task.assignee_id ?? '') : config.user.id),
    due_date: task?.due_date ?? '',
    estimate_min: task?.estimate_min ? String(task.estimate_min) : '',
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [message, setMessage] = useState<string | null>(null);
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));

  async function submit(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setMessage(null);
    try {
      if (task) {
        // Send every field so clearing one clears it.
        await send('PATCH', `tasks/${task.id}`, values);
      } else {
        await send('POST', 'tasks', { ...compact(values), project_id: project.id });
      }
      onSaved();
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setMessage(err.message);
      }
    }
  }

  return (
    <form className="ccrm-form ccrm-subform" onSubmit={submit}>
      {message && <p className="ccrm-error" role="alert">{message}</p>}
      <div className="ccrm-form__grid">
        <Field label="Task" error={errors.title} wide><input value={values.title} onChange={set('title')} autoFocus /></Field>
        <Field label="Stage" error={errors.stage_key}>
          <select value={values.stage_key} onChange={set('stage_key')}>
            <option value="">No stage</option>
            {project.stages.map((s) => <option key={s.key} value={s.key}>{s.name}</option>)}
          </select>
        </Field>
        <Field label="Status" error={errors.status}>
          <select value={values.status} onChange={set('status')}>
            {TASK_STATUSES.map((s) => <option key={s.key} value={s.key}>{s.name}</option>)}
          </select>
        </Field>
        <Field label="Assigned to" error={errors.assignee_id}>
          <select value={values.assignee_id} onChange={set('assignee_id')}>
            <option value="">Nobody</option>
            {team.map((m) => <option key={m.id} value={String(m.id)}>{m.name}</option>)}
          </select>
        </Field>
        <Field label="Due date" error={errors.due_date}><input type="date" value={values.due_date} onChange={set('due_date')} /></Field>
        <Field label="Priority" error={errors.priority}>
          <select value={values.priority} onChange={set('priority')}>{PRIORITIES.map((x) => <option key={x} value={x}>{label(x)}</option>)}</select>
        </Field>
        <Field label="Estimate (minutes)" error={errors.estimate_min}><input inputMode="numeric" value={values.estimate_min} onChange={set('estimate_min')} /></Field>
        <Field label="Details" error={errors.description} wide><textarea rows={3} value={values.description} onChange={set('description')} /></Field>
      </div>
      <div className="ccrm-form__actions">
        {onArchive && <button type="button" className="ccrm-link" onClick={onArchive}>Remove task</button>}
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary" disabled={!values.title.trim()}>{task ? 'Save task' : 'Add task'}</button>
      </div>
    </form>
  );
}

function ProjectDetailsPanel({ project, team, writable, onSaved }: { project: Project; team: TeamMember[]; writable: boolean; onSaved: () => void }) {
  const [values, setValues] = useState({
    name: project.name,
    priority: project.priority,
    manager_id: project.manager_id !== null ? String(project.manager_id) : '',
    start_date: project.start_date ?? '',
    due_date: project.due_date ?? '',
    budget: project.budget?.amount ?? '',
    currency: project.currency,
    description: project.description ?? '',
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [status, setStatus] = useState<string | null>(null);
  const set = (k: keyof typeof values) => (e: { target: { value: string } }) => setValues((v) => ({ ...v, [k]: e.target.value }));

  async function save(e: FormEvent) {
    e.preventDefault();
    setErrors({});
    setStatus(null);
    try {
      await send('PATCH', `projects/${project.id}`, values);
      onSaved();
    } catch (err) {
      if (err instanceof ApiError) {
        setErrors(err.fields);
        setStatus(err.message);
      }
    }
  }

  return (
    <Panel title="Details">
      <form className="ccrm-form ccrm-form--stacked" onSubmit={save}>
        <Field label="Name" error={errors.name}><input value={values.name} onChange={set('name')} disabled={!writable} /></Field>
        <Field label="Project manager" error={errors.manager_id}>
          <select value={values.manager_id} onChange={set('manager_id')} disabled={!writable}>
            <option value="">Nobody</option>
            {team.map((m) => <option key={m.id} value={String(m.id)}>{m.name}</option>)}
          </select>
        </Field>
        <Field label="Priority" error={errors.priority}>
          <select value={values.priority} onChange={set('priority')} disabled={!writable}>{PRIORITIES.map((x) => <option key={x} value={x}>{label(x)}</option>)}</select>
        </Field>
        <Field label="Start date" error={errors.start_date}><input type="date" value={values.start_date} onChange={set('start_date')} disabled={!writable} /></Field>
        <Field label="Due date" error={errors.due_date}><input type="date" value={values.due_date} onChange={set('due_date')} disabled={!writable} /></Field>
        <Field label="Budget" error={errors.budget}><input inputMode="decimal" value={values.budget} onChange={set('budget')} disabled={!writable} /></Field>
        <Field label="Currency" error={errors.currency}>
          <select value={values.currency} onChange={set('currency')} disabled={!writable}>{CURRENCIES.map((c) => <option key={c}>{c}</option>)}</select>
        </Field>
        <Field label="Notes" error={errors.description}><textarea rows={4} value={values.description} onChange={set('description')} disabled={!writable} /></Field>
        {writable && (
          <div className="ccrm-form__actions">
            {status && <span className="ccrm-muted">{status}</span>}
            <button className="ccrm-button ccrm-button--primary" type="submit">Save details</button>
          </div>
        )}
      </form>
    </Panel>
  );
}
