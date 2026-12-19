import { useEffect, useState } from 'react';
import { get, send } from '../api';
import { Panel, useLoad } from '../components';
import { can, config } from '../config';
import { navigate } from '../router';
import { loadTeam } from '../team';
import { formatDate, formatMoney, localDate, Task, TeamMember, TodayData } from '../types';
import { TaskRow } from './ProjectDetail';
import { Progress } from './Projects';

/** Start-of-day view: my tasks by due date, deals closing soon, projects due soon. */
export function Today() {
  const date = localDate();
  const today = useLoad(() => get<TodayData>(`today?date=${date}`), [date]);
  const [team, setTeam] = useState<TeamMember[]>([]);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => { void loadTeam().then(setTeam); }, []);
  const writable = can('ccrm_projects_write');
  const firstName = config.user.name.split(' ')[0];

  async function toggle(t: Task) {
    setError(null);
    try {
      await send('POST', `tasks/${t.id}/move`, { status: t.status === 'done' ? 'todo' : 'done' });
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not update the task.');
    }
    today.reload();
  }

  const d = today.data;
  const taskSection = (title: string, tasks: Task[], empty: string) => (
    <Panel title={`${title}${tasks.length ? ` (${tasks.length})` : ''}`}>
      {tasks.length === 0 ? <p className="ccrm-muted">{empty}</p> : (
        <ul className="ccrm-list">
          {tasks.map((t) => <TaskRow key={t.id} task={t} team={team} writable={writable} onToggle={(x) => void toggle(x)} context />)}
        </ul>
      )}
    </Panel>
  );

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <header className="ccrm-screen__header">
        <div>
          <h1>Today</h1>
          <p className="ccrm-muted">
            Hello {firstName}. {new Date().toLocaleDateString('en-CA', { weekday: 'long', month: 'long', day: 'numeric' })}
          </p>
        </div>
      </header>
      {(error ?? today.error) && <p className="ccrm-error" role="alert">{error ?? today.error}</p>}
      {!d && !today.error && <p className="ccrm-muted">Loading…</p>}
      {d && (
        <div className="ccrm-columns">
          <div className="ccrm-columns__main">
            {can('ccrm_projects_read') ? (
              <>
                {d.overdue.length > 0 && taskSection('Overdue', d.overdue, '')}
                {taskSection('Due today', d.today, 'Nothing due today.')}
                {taskSection('Next 7 days', d.week, 'Nothing due this week.')}
                {d.undated.length > 0 && taskSection('No due date', d.undated, '')}
              </>
            ) : (
              <p className="ccrm-muted">You do not have access to projects.</p>
            )}
            <p className="ccrm-muted ccrm-small">Only tasks assigned to you are shown here.</p>
          </div>
          <div className="ccrm-columns__side">
            {can('ccrm_clients_read') && (
              <Panel title="Deals closing in 2 weeks">
                {d.deals_closing.length === 0 ? <p className="ccrm-muted">None.</p> : (
                  <ul className="ccrm-list">
                    {d.deals_closing.map((deal) => (
                      <li key={deal.id} className="ccrm-list__item">
                        <div>
                          <a href={`/app/clients/${deal.client_id}`} onClick={(e) => { e.preventDefault(); navigate(`/clients/${deal.client_id}`); }}>{deal.title}</a>
                          <div className="ccrm-muted ccrm-small">
                            {[deal.client_name, formatMoney(deal.value), deal.expected_close ? `close ${formatDate(deal.expected_close)}` : null].filter(Boolean).join(' · ')}
                          </div>
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </Panel>
            )}
            {can('ccrm_projects_read') && (
              <Panel title="Projects due in 2 weeks">
                {d.projects_due.length === 0 ? <p className="ccrm-muted">None.</p> : (
                  <ul className="ccrm-list">
                    {d.projects_due.map((p) => (
                      <li key={p.id} className="ccrm-list__item">
                        <div className="ccrm-grow">
                          <a href={`/app/projects/${p.id}`} onClick={(e) => { e.preventDefault(); navigate(`/projects/${p.id}`); }}>{p.name}</a>
                          <div className="ccrm-muted ccrm-small">{[p.client_name, `due ${formatDate(p.due_date)}`].filter(Boolean).join(' · ')}</div>
                          <Progress pct={p.progress_pct} />
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </Panel>
            )}
          </div>
        </div>
      )}
    </section>
  );
}
