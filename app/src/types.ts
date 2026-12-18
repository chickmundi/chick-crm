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
  created_at: string;
  updated_at: string;
  archived_at: string | null;
}

export function stageLabel(stage: string): string {
  const s = stage.replace(/_/g, ' ');
  return s.charAt(0).toUpperCase() + s.slice(1);
}
