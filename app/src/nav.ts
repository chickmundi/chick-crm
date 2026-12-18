/** Sidebar sections. Modules not built yet show which roadmap phase brings them. */
export interface NavItem {
  path: string;
  label: string;
  capability: string;
  phase?: number;
}

export const NAV: NavItem[] = [
  { path: '/', label: 'Dashboard', capability: 'ccrm_access', phase: 6 },
  { path: '/clients', label: 'Clients', capability: 'ccrm_clients_read' },
  { path: '/deals', label: 'Deals', capability: 'ccrm_clients_read' },
  { path: '/projects', label: 'Website projects', capability: 'ccrm_projects_read', phase: 2 },
  { path: '/research', label: 'Research', capability: 'ccrm_research_run', phase: 2 },
  { path: '/prompts', label: 'Prompt generator', capability: 'ccrm_projects_read', phase: 3 },
  { path: '/finance', label: 'Quotes & invoices', capability: 'ccrm_finance_read', phase: 4 },
  { path: '/maintenance', label: 'Maintenance', capability: 'ccrm_projects_read', phase: 5 },
  { path: '/settings', label: 'Settings', capability: 'ccrm_settings_manage', phase: 1 },
];
