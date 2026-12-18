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
  subject_type: 'client' | 'deal' | 'contact';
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
