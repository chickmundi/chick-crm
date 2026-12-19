import { useState } from 'react';
import { ApiError, get, send } from '../api';
import { Panel, useLoad } from '../components';
import { can } from '../config';
import { DiscoveryForm, DiscoveryQuestion } from '../types';
import { FactReview } from './ResearchRun';

const FORM_STATUS: Record<DiscoveryForm['status'], string> = {
  open: 'Waiting for the client',
  submitted: 'Answered',
  closed: 'Closed',
  expired: 'Expired',
};

/**
 * Discovery wizard, agency side: see which questions are still open for this client, make a
 * private link for the client to answer them, and review the answers that come back.
 */
export function DiscoveryPanel({ clientId }: { clientId: string }) {
  const [language, setLanguage] = useState<'fr' | 'en'>('fr');
  const data = useLoad(() => get<{ questions: DiscoveryQuestion[]; forms: DiscoveryForm[] }>(`clients/${clientId}/discovery?language=${language}`), [clientId, language]);
  const [skipped, setSkipped] = useState<Record<string, boolean>>({});
  const [choosing, setChoosing] = useState(false);
  const [link, setLink] = useState<string | null>(null);
  const [copied, setCopied] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [tick, setTick] = useState(0);
  const writable = can('ccrm_clients_write');

  const questions = data.data?.questions ?? [];
  const forms = data.data?.forms ?? [];
  const chosen = questions.filter((q) => !skipped[q.key]);
  const answered = forms.some((f) => f.status === 'submitted');

  async function createLink() {
    setBusy(true);
    setError(null);
    try {
      const form = await send<DiscoveryForm>('POST', `clients/${clientId}/discovery`, { language, keys: chosen.map((q) => q.key) });
      setLink(form.url ?? null);
      setCopied(false);
      setChoosing(false);
      data.reload();
    } catch (e) {
      setError(e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : 'Could not make the link.');
    } finally {
      setBusy(false);
    }
  }

  async function close(id: string) {
    await send('POST', `discovery/${id}/close`);
    data.reload();
  }

  return (
    <>
      <Panel
        title="Questions for the client"
        actions={writable && questions.length > 0 && !choosing ? <button className="ccrm-button" onClick={() => setChoosing(true)}>Make a link for the client</button> : undefined}
      >
        {data.error && <p className="ccrm-error">{data.error}</p>}
        {data.data && questions.length === 0 && <p className="ccrm-muted">Nothing left to ask: every question already has a verified answer.</p>}
        {data.data && questions.length > 0 && !choosing && (
          <p className="ccrm-muted">
            {questions.length} questions are still open for this client. The client is asked only these; what research found but nobody confirmed is shown to them as a suggestion.
          </p>
        )}
        {choosing && (
          <div className="ccrm-discovery">
            <div className="ccrm-form__row">
              <label>
                Language{' '}
                <select value={language} onChange={(e) => setLanguage(e.target.value as 'fr' | 'en')}>
                  <option value="fr">Français</option>
                  <option value="en">English</option>
                </select>
              </label>
              <span className="ccrm-muted ccrm-small">Untick what you'd rather ask yourself.</span>
            </div>
            <ul className="ccrm-discovery__list">
              {questions.map((q) => (
                <li key={q.key}>
                  <label>
                    <input type="checkbox" checked={!skipped[q.key]} onChange={(e) => setSkipped((s) => ({ ...s, [q.key]: !e.target.checked }))} />{' '}
                    {q.label}
                    {q.suggestion && <span className="ccrm-muted ccrm-small"> · suggestion: {q.suggestion.split('\n').join(', ')}</span>}
                  </label>
                </li>
              ))}
            </ul>
            <div className="ccrm-form__row">
              <button className="ccrm-button ccrm-button--primary" disabled={busy || chosen.length === 0} onClick={() => void createLink()}>
                {busy ? 'Making…' : `Make link (${chosen.length} questions)`}
              </button>
              <button className="ccrm-link" onClick={() => setChoosing(false)}>Cancel</button>
            </div>
          </div>
        )}
        {error && <p className="ccrm-error">{error}</p>}
        {link && (
          <div className="ccrm-notice">
            <p>Private link for the client, valid 30 days. Copy it now: it is shown only once.</p>
            <div className="ccrm-form__row">
              <code className="ccrm-code">{link}</code>
              <button className="ccrm-button" onClick={() => { void navigator.clipboard?.writeText(link).then(() => setCopied(true)); }}>{copied ? 'Copied' : 'Copy'}</button>
            </div>
            <p className="ccrm-muted ccrm-small">Nothing is sent automatically: send it to the client yourself. Making a new link turns this one off.</p>
          </div>
        )}
        {forms.length > 0 && (
          <ul className="ccrm-list">
            {forms.map((f) => (
              <li key={f.id} className="ccrm-list__item">
                <span>
                  Link of {f.created_at.slice(0, 10)} · {f.question_count} questions · {f.language.toUpperCase()}
                </span>
                <span className="ccrm-list__actions">
                  <span className="ccrm-muted ccrm-small">
                    {FORM_STATUS[f.status]}{f.status === 'submitted' && ` on ${(f.submitted_at ?? '').slice(0, 10)}, ${f.answered_count} answers`}
                  </span>
                  {writable && f.status === 'open' && <button className="ccrm-link" onClick={() => void close(f.id)}>Turn off</button>}
                </span>
              </li>
            ))}
          </ul>
        )}
      </Panel>
      {answered && (
        <>
          <p className="ccrm-muted ccrm-small">The client's answers wait for your review below before they change the client record.</p>
          <FactReview clientId={clientId} tick={tick} />
          {writable && <p><button className="ccrm-link" onClick={() => { setTick((t) => t + 1); data.reload(); }}>Refresh questions</button></p>}
        </>
      )}
    </>
  );
}
