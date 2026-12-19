import { createRoot } from 'react-dom/client';
import { get } from './api';
import { useLoad } from './components';
import { CommandPalette } from './CommandPalette';
import { can, config } from './config';
import { NAV } from './nav';
import { navigate, usePath } from './router';
import { Account, TwoFactorStatus } from './screens/Account';
import { ClientDetail } from './screens/ClientDetail';
import { Clients } from './screens/Clients';
import { Deals } from './screens/Deals';
import { ProjectDetail } from './screens/ProjectDetail';
import { Projects } from './screens/Projects';
import { Today } from './screens/Today';
import { Research } from './screens/Research';
import { ResearchRunPage } from './screens/ResearchRun';
import { ReportScreen } from './screens/Report';
import { PromptScreen, PromptsScreen } from './screens/Prompts';
import { FinanceDocScreen, FinanceScreen } from './screens/Finance';
import './styles.css';

function App() {
  const path = usePath();
  const security = useLoad(() => get<TwoFactorStatus>('me/two-factor'), []);
  const mustSetUp2fa = security.data?.required === true && !security.data.enabled;
  const clientId = /^\/clients\/([0-9a-f-]{36})$/i.exec(path)?.[1];
  const projectId = /^\/projects\/([0-9a-f-]{36})$/i.exec(path)?.[1];
  const runId = /^\/research\/([0-9a-f-]{36})$/i.exec(path)?.[1];
  const reportId = /^\/research\/reports\/([0-9a-f-]{36})$/i.exec(path)?.[1];
  const promptId = /^\/prompts\/([0-9a-f-]{36})$/i.exec(path)?.[1];
  const financeId = /^\/finance\/([0-9a-f-]{36})$/i.exec(path)?.[1];
  const section = NAV.find((n) => (n.path === '/' ? path === '/' : path.startsWith(n.path)));

  return (
    <div className="ccrm-shell">
      <aside className="ccrm-sidebar">
        <div className="ccrm-brand">Chick CRM</div>
        <nav>
          {NAV.filter((n) => can(n.capability)).map((n) => (
            <a
              key={n.path}
              href={`/app${n.path}`}
              className={section?.path === n.path ? 'is-active' : ''}
              onClick={(e) => {
                e.preventDefault();
                navigate(n.path);
              }}
            >
              {n.label}
            </a>
          ))}
        </nav>
        <div className="ccrm-sidebar__footer">
          <span className="ccrm-muted">⌘K to jump</span>
          <span>{config.user.name}</span>
          <a href={config.logoutUrl}>Log out</a>
        </div>
      </aside>
      <main className="ccrm-main">
        {mustSetUp2fa ? (
          <Account forced onChange={security.reload} />
        ) : section?.path === '/settings' ? (
          <Account onChange={security.reload} />
        ) : section?.path === '/clients' && can('ccrm_clients_read') ? (
          clientId ? <ClientDetail key={clientId} id={clientId} /> : <Clients />
        ) : section?.path === '/deals' && can('ccrm_clients_read') ? (
          <Deals />
        ) : section?.path === '/projects' && can('ccrm_projects_read') ? (
          projectId ? <ProjectDetail key={projectId} id={projectId} /> : <Projects />
        ) : section?.path === '/research' && can('ccrm_clients_read') ? (
          reportId ? <ReportScreen key={reportId} id={reportId} /> : runId ? <ResearchRunPage key={runId} id={runId} /> : <Research />
        ) : section?.path === '/prompts' && can('ccrm_projects_read') && can('ccrm_clients_read') ? (
          promptId ? <PromptScreen key={promptId} id={promptId} /> : <PromptsScreen />
        ) : section?.path === '/finance' && can('ccrm_finance_read') ? (
          financeId ? <FinanceDocScreen key={financeId} id={financeId} /> : <FinanceScreen />
        ) : section?.path === '/' ? (
          <Today />
        ) : section && can(section.capability) ? (
          <section className="ccrm-screen">
            <h1>{section.label}</h1>
            <div className="ccrm-empty">
              <p>This module is planned for phase {section.phase} of the roadmap.</p>
            </div>
          </section>
        ) : (
          <section className="ccrm-screen">
            <h1>Not found</h1>
            <p className="ccrm-muted">This page does not exist or you do not have access to it.</p>
          </section>
        )}
      </main>
      <CommandPalette />
    </div>
  );
}

const root = document.getElementById('ccrm-root');
if (root) {
  createRoot(root).render(<App />);
}
