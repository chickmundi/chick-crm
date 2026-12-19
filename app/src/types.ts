export const LIFECYCLE_STAGES = [
  'new_lead', 'researching', 'contacted', 'discovery', 'proposal_sent', 'negotiation',
  'won', 'onboarding', 'active_project', 'awaiting_client', 'completed', 'maintenance',
  'lost_archived',
] as const;
export type LifecycleStage = (typeof LIFECYCLE_STAGES)[number];

export const CURRENCIES = ['CAD', 'USD', 'XAF'] as const;

export interface Client {
  id: string;
  display_name: string;
  legal_name: string | null;
  industry: string | null;
  website_url: string | null;
  email: string | null;
  phone: string | null;
  city: string | null;
  region: string | null;
  country: string | null;
  preferred_language: 'en' | 'fr';
  default_currency: (typeof CURRENCIES)[number];
  lifecycle_stage: LifecycleStage;
  lifecycle_override: boolean;
  address_line?: string | null;
  lead_source?: string | null;
  description?: string | null;
  created_at: string;
  updated_at: string;
  archived_at: string | null;
}

export function stageLabel(stage: string): string {
  const s = stage.replace(/_/g, ' ');
  return s.charAt(0).toUpperCase() + s.slice(1);
}

export interface MoneyValue {
  amount_minor: number;
  currency: string;
  amount: string;
}

export interface Contact {
  id: string;
  first_name: string | null;
  last_name: string | null;
  email: string | null;
  phone: string | null;
  whatsapp: string | null;
  job_title: string | null;
  preferred_language: 'en' | 'fr' | null;
  consent_email: boolean;
  consent_source: string | null;
  consent_at: string | null;
  notes: string | null;
  link?: { role: string | null; is_primary: boolean };
}

export interface Stage {
  id: string;
  pipeline_id: string;
  key: string;
  name: string;
  kind: 'open' | 'won' | 'lost';
  probability: number;
  position: number;
}

export interface Pipeline {
  id: string;
  name: string;
  is_default: boolean;
  stages: Stage[];
}

export interface Deal {
  id: string;
  client_id: string;
  client_name?: string | null;
  primary_contact_id: string | null;
  pipeline_id: string;
  stage_id: string;
  title: string;
  value_minor: number | null;
  value: MoneyValue | null;
  currency: string;
  probability: number | null;
  expected_close: string | null;
  lost_reason: string | null;
  notes: string | null;
  position: number;
  closed_at: string | null;
}

export interface Activity {
  id: string;
  subject_type: 'client' | 'deal' | 'contact' | 'project';
  subject_id: string;
  kind: string;
  summary: string;
  body: string | null;
  occurred_at: string;
  source: 'manual' | 'system' | string;
  verified_by_integration: boolean;
  created_by: number | null;
}

export function contactName(c: Pick<Contact, 'first_name' | 'last_name' | 'email'>): string {
  const name = [c.first_name, c.last_name].filter(Boolean).join(' ');
  return name || c.email || 'Unnamed contact';
}

/** Formats integer minor units for display, e.g. 450050 CAD -> "$4,500.50". XAF has no decimals. */
export function formatMoney(value: MoneyValue | null): string {
  if (!value) return '—';
  const decimals = value.currency === 'XAF' ? 0 : 2;
  const amount = value.amount_minor / 10 ** decimals;
  try {
    return new Intl.NumberFormat('en-CA', {
      style: 'currency',
      currency: value.currency,
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals,
    }).format(amount);
  } catch {
    return `${value.amount} ${value.currency}`;
  }
}

/** Stored times are UTC "Y-m-d H:i:s"; show them in the viewer's time zone. */
export function formatDateTime(utc: string): string {
  const date = new Date(utc.replace(' ', 'T') + 'Z');
  return date.toLocaleString('en-CA', { dateStyle: 'medium', timeStyle: 'short' });
}

export const PROJECT_STATUSES = ['active', 'on_hold', 'completed', 'cancelled'] as const;
export const TASK_STATUSES = [
  { key: 'todo', name: 'To do' },
  { key: 'in_progress', name: 'In progress' },
  { key: 'review', name: 'Review' },
  { key: 'done', name: 'Done' },
] as const;
export type TaskStatus = (typeof TASK_STATUSES)[number]['key'];
export const PRIORITIES = ['low', 'normal', 'high', 'urgent'] as const;

export interface WorkflowStage {
  key: string;
  name: string;
}

export interface ProjectType {
  id: string;
  key: string;
  name: string;
  description: string | null;
  template: { stages: WorkflowStage[]; tasks: { stage: string; title: string; offset_days: number }[] };
}

export interface Project {
  id: string;
  client_id: string;
  client_name?: string | null;
  deal_id: string | null;
  type_id: string | null;
  name: string;
  status: (typeof PROJECT_STATUSES)[number];
  stage_key: string | null;
  stages: WorkflowStage[];
  priority: (typeof PRIORITIES)[number];
  manager_id: number | null;
  start_date: string | null;
  due_date: string | null;
  budget: MoneyValue | null;
  currency: string;
  progress_pct: number;
  next_action: string | null;
  description: string | null;
  tasks_total?: number;
  tasks_done?: number;
  tasks_overdue?: number;
}

export interface Task {
  id: string;
  project_id: string;
  project_name?: string;
  client_name?: string | null;
  title: string;
  description: string | null;
  status: TaskStatus;
  priority: (typeof PRIORITIES)[number];
  stage_key: string | null;
  assignee_id: number | null;
  due_date: string | null;
  estimate_min: number | null;
  position: number;
  completed_at: string | null;
}

export interface TeamMember {
  id: number;
  name: string;
}

export interface TodayData {
  date: string;
  overdue: Task[];
  today: Task[];
  week: Task[];
  undated: Task[];
  deals_closing: Deal[];
  projects_due: Project[];
}

/** Local calendar date as YYYY-MM-DD (not UTC), so "today" is David's today. */
export function localDate(d = new Date()): string {
  const copy = new Date(d);
  copy.setMinutes(copy.getMinutes() - copy.getTimezoneOffset());
  return copy.toISOString().slice(0, 10);
}

export function formatDate(ymd: string | null): string {
  if (!ymd) return '—';
  const [y, m, d] = ymd.split('-').map(Number);
  return new Date(y ?? 1970, (m ?? 1) - 1, d ?? 1).toLocaleDateString('en-CA', { month: 'short', day: 'numeric', year: 'numeric' });
}

export function label(key: string): string {
  return stageLabel(key);
}

export interface ResearchStep {
  step_key: string;
  status: 'pending' | 'running' | 'waiting' | 'done' | 'failed' | 'skipped';
  message: string | null;
}

export interface BusinessCandidate {
  id: string;
  name: string;
  address: string | null;
  phone: string | null;
  website_url: string | null;
  maps_url: string | null;
  source_url: string | null;
  note: string | null;
}

export interface ResearchRun {
  id: string;
  client_id: string;
  client_name?: string | null;
  query_name: string;
  query_location: string | null;
  website_url: string | null;
  status: 'identifying' | 'needs_pick' | 'researching' | 'review' | 'completed' | 'cancelled';
  mode: string;
  chosen_candidate_id: string | null;
  created_at: string;
  facts_to_review?: number;
  facts_verified?: number;
  steps?: ResearchStep[];
  candidates?: BusinessCandidate[];
  prompt?: string;
  google_available?: boolean;
}

export interface Fact {
  id: string;
  subject_id: string;
  run_id: string | null;
  field_key: string;
  label: string;
  group: string;
  value: string;
  source_type: 'web_page' | 'places' | 'pagespeed' | 'upload' | 'wizard' | 'user' | 'ai';
  source_url: string | null;
  evidence_quote: string | null;
  confidence: 'high' | 'medium' | 'low';
  status: 'unverified' | 'verified' | 'ai_assumption' | 'needs_confirmation' | 'rejected';
  accepted_at: string | null;
  created_at: string;
}

export interface FactField {
  key: string;
  label: string;
  group: string;
  kind: string;
  multi: boolean;
  client_field: string | null;
}

export interface Competitor {
  id: string;
  name: string;
  website_url: string | null;
  reason: string | null;
  source_url: string | null;
  status: 'suggested' | 'accepted' | 'removed';
}

export interface ImportSummary {
  facts_added: number;
  duplicates: number;
  candidates: number;
  competitors_added: number;
  skipped: string[];
  run: ResearchRun;
}

export const FACT_STATUS_LABELS: Record<Fact['status'], string> = {
  unverified: 'To review',
  verified: 'Verified',
  ai_assumption: 'AI assumption',
  needs_confirmation: 'Ask the client',
  rejected: 'Rejected',
};

/** Host name of a link, for showing where a fact came from. */
export function hostOf(url: string | null): string {
  if (!url) return '';
  try {
    return new URL(url).hostname.replace(/^www\./, '');
  } catch {
    return '';
  }
}

/** Only http(s) links from research are ever made clickable. */
export function safeHref(url: string | null): string | undefined {
  return url && /^https?:\/\//i.test(url) ? url : undefined;
}

export interface WebsiteFinding {
  key: string;
  level: 'good' | 'warning' | 'problem';
  title: string;
  detail: string;
  pages: string[];
}

export interface SpeedAudit {
  id: string;
  url: string;
  kind: 'mobile' | 'desktop';
  performance: number | null;
  accessibility: number | null;
  seo: number | null;
  best_practices: number | null;
  metrics: Record<string, { title: string; display: string | null; score: number | null } | string> | null;
  findings: { id: string; title: string; display: string | null; score: number }[] | null;
  screenshot: string | null;
  created_at: string;
}

export interface WebsiteOverview {
  run_id: string;
  website_url: string | null;
  crawl: { step: ResearchStep; progress: { pages_read: number; max_pages: number; queued: number } | null };
  checks: {
    id: string;
    url: string;
    created_at: string;
    metrics: { good: number; warning: number; problem: number; pages_read: number } | null;
    findings: {
      findings: WebsiteFinding[];
      pages: { url: string; status: number; title: string | null }[];
      platforms: string[];
      generator: string | null;
    } | null;
  } | null;
  speed_step: ResearchStep;
  speed: { mobile: SpeedAudit | null; desktop: SpeedAudit | null };
  speed_running: boolean;
  pagespeed_configured: boolean;
  pages: { id: string; url: string; title: string | null; http_status: number | null }[];
}

export interface ReportSection {
  key: string;
  title: string;
  body: string;
  edited: boolean;
}

export interface ReportSource {
  n: number;
  label: string;
  url: string | null;
}

export interface ReportSummary {
  id: string;
  client_id: string;
  run_id: string | null;
  version: number;
  language: 'en' | 'fr';
  title: string;
  status: 'draft' | 'final';
  shared: boolean;
  share_expires_at: string | null;
  created_at: string;
  updated_at: string;
  finalized_at: string | null;
}

export interface Report extends ReportSummary {
  client_name: string | null;
  sections: ReportSection[];
  sources: ReportSource[];
  cited_sources: ReportSource[];
  facts_to_review: number;
  print_url: string;
  share_url?: string;
}

export interface DiscoveryQuestion {
  key: string;
  kind: string;
  label: string;
  help: string;
  options: string[];
  suggestion: string | null;
}

export interface DiscoveryForm {
  id: string;
  client_id: string;
  language: 'en' | 'fr';
  status: 'open' | 'submitted' | 'closed' | 'expired';
  expires_at: string;
  answered_count: number;
  question_count: number;
  submitted_at: string | null;
  created_at: string;
  url?: string;
}

export interface PromptSection {
  key: string;
  title: string;
  body: string;
  edited: boolean;
}

export interface PromptSummary {
  id: string;
  client_id: string;
  project_id: string | null;
  version: number;
  title: string;
  status: 'draft' | 'final';
  created_at: string;
  updated_at: string;
  finalized_at: string | null;
  client_name: string | null;
}

export interface BuildPrompt extends PromptSummary {
  sections: PromptSection[];
  stale: string[];
  facts_to_review: number;
  full_text: string;
  rebuilt?: string[];
}

export type FinanceKind = 'quote' | 'invoice';

export interface FinanceLine {
  description: string;
  quantity: string;
  unit_price: string;
  unit_price_minor: number;
  taxable: boolean;
  total_minor: number;
  total: string;
}

export interface FinanceTax {
  key: string;
  name: string;
  rate: number;
  rate_text: string;
  base_minor: number;
  amount_minor: number;
}

export interface FinanceDocSummary {
  id: string;
  kind: FinanceKind;
  number: string | null;
  client_id: string;
  client_name?: string | null;
  project_id: string | null;
  quote_id: string | null;
  status: 'draft' | 'sent' | 'accepted' | 'declined' | 'issued' | 'paid' | 'void';
  language: 'fr' | 'en';
  currency: 'CAD' | 'USD' | 'XAF';
  title: string | null;
  issue_date: string | null;
  due_date: string | null;
  subtotal: string;
  tax: string;
  total: string;
  paid: string;
  balance: string;
  balance_minor: number;
  total_minor: number;
  overdue: boolean;
  days_overdue: number;
  expired: boolean;
  created_at: string;
}

export interface FinancePayment {
  id: string;
  amount: string;
  amount_minor: number;
  currency: string;
  paid_on: string;
  method: string;
  reference: string | null;
  note: string | null;
  voided_at: string | null;
}

export interface FinanceDoc extends FinanceDocSummary {
  tax_code: string;
  lines: FinanceLine[];
  taxes: FinanceTax[];
  notes: string | null;
  terms: string | null;
  void_reason: string | null;
  payments: FinancePayment[];
  quote_number: string | null;
  invoice_id: string | null;
  print_url: string;
}

export interface FinanceList {
  documents: FinanceDocSummary[];
  outstanding: { currency: string; balance: string; overdue: string; invoices: number; overdue_invoices: number }[];
}

export interface FinanceMeta {
  tax_codes: { code: string; label: string }[];
  payment_methods: string[];
  default_tax_code: string;
  ready: boolean;
  has_gst_number: boolean;
  has_qst_number: boolean;
}

export interface FinanceSettings {
  business_name: string;
  address: string;
  email: string;
  phone: string;
  website: string;
  gst_number: string;
  qst_number: string;
  payment_instructions: string;
  terms: string;
  payment_terms_days: number;
  quote_valid_days: number;
  quote_prefix: string;
  invoice_prefix: string;
  default_tax_code: string;
}
