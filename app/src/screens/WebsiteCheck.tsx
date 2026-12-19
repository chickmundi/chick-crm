import { useEffect, useRef, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Panel, useLoad } from '../components';
import { navigate } from '../router';
import { SpeedAudit, WebsiteFinding, WebsiteOverview } from '../types';
import { ExternalLink } from './ResearchRun';

const LEVEL_LABEL: Record<WebsiteFinding['level'], string> = { problem: 'Problem', warning: 'To improve', good: 'Good' };

/** What the CRM read on the business's own website: SEO/technical checks, speed scores and the pages read. */
export function WebsitePanel({ runId, canRun, closed, onFinished }: { runId: string; canRun: boolean; closed: boolean; onFinished: () => void }) {
  const overview = useLoad(() => get<WebsiteOverview>(`research/runs/${runId}/website`), [runId]);
  const [error, setError] = useState<string | null>(null);
  const [showGood, setShowGood] = useState(false);
  const wasBusy = useRef(false);
  const o = overview.data;
  const reading = o?.crawl.step.status === 'running';
  const busy = !!o && (reading || o.speed_running);

  // While a read or a speed check runs in the background, look again every few seconds.
  useEffect(() => {
    if (busy) {
      wasBusy.current = true;
      const timer = window.setTimeout(() => overview.reload(), 4000);
      return () => window.clearTimeout(timer);
    }
    if (wasBusy.current) {
      wasBusy.current = false;
      onFinished();
    }
    return undefined;
  }, [busy, o]); // eslint-disable-line react-hooks/exhaustive-deps

  async function start(path: 'read' | 'speed') {
    setError(null);
    try {
      await send('POST', `research/runs/${runId}/website/${path}`);
      overview.reload();
    } catch (e) {
      setError(e instanceof ApiError ? (Object.values(e.fields)[0] ?? e.message) : 'Could not start.');
    }
  }

  if (overview.error) return <Panel title="Website check"><p className="ccrm-error">{overview.error}</p></Panel>;
  if (!o) return <Panel title="Website check"><p className="ccrm-muted">Loading…</p></Panel>;
  if (!o.website_url) {
    return <Panel title="Website check"><p className="ccrm-muted">Once the business's website is known, the CRM reads it and checks its SEO and speed.</p></Panel>;
  }

  const findings = o.checks?.findings?.findings ?? [];
  const counts = o.checks?.metrics;
  const actions = canRun && !closed ? (
    <div className="ccrm-form__row">
      <button className="ccrm-button" disabled={reading} onClick={() => void start('read')}>{o.checks ? 'Read again' : 'Read the website'}</button>
      <button className="ccrm-button" disabled={o.speed_running || !o.pagespeed_configured} onClick={() => void start('speed')}
        title={o.pagespeed_configured ? undefined : 'Add a free Google PageSpeed key in Settings & security'}>
        {o.speed.mobile || o.speed.desktop ? 'Measure speed again' : 'Measure speed'}
      </button>
    </div>
  ) : undefined;

  return (
    <Panel title="Website check" actions={actions}>
      {error && <p className="ccrm-error">{error}</p>}
      <p className="ccrm-muted ccrm-small">
        <ExternalLink url={o.website_url} />
        {o.checks?.findings?.platforms?.length ? <> · Built with {o.checks.findings.platforms.join(', ')}</> : null}
        {o.checks && <> · Read {new Date(o.checks.created_at.replace(' ', 'T') + 'Z').toLocaleString()}</>}
      </p>

      {reading && (
        <p className="ccrm-notice" role="status">
          Reading the website… {o.crawl.progress ? `${o.crawl.progress.pages_read} of up to ${o.crawl.progress.max_pages} pages` : 'starting'}
        </p>
      )}
      {o.crawl.step.status === 'failed' && <p className="ccrm-error">{o.crawl.step.message}</p>}

      <h3 className="ccrm-subhead">Speed (Google PageSpeed)</h3>
      {!o.pagespeed_configured && (
        <p className="ccrm-muted ccrm-small">
          Speed scores need a free Google key.{' '}
          <a href="/app/settings" onClick={(e) => { e.preventDefault(); navigate('/settings'); }}>Add it in Settings & security</a>.
        </p>
      )}
      {o.speed_running && <p className="ccrm-notice" role="status">Measuring speed on phone and computer… this takes about a minute.</p>}
      {o.speed_step.status === 'failed' && <p className="ccrm-error">{o.speed_step.message}</p>}
      {(o.speed.mobile || o.speed.desktop) && (
        <div className="ccrm-speed">
          {o.speed.mobile && <SpeedCard audit={o.speed.mobile} />}
          {o.speed.desktop && <SpeedCard audit={o.speed.desktop} />}
        </div>
      )}

      {o.checks && (
        <>
          <h3 className="ccrm-subhead">
            SEO and technical checks
            {counts && <span className="ccrm-muted ccrm-small"> · {counts.problem} problem(s), {counts.warning} to improve, {counts.good} good, {counts.pages_read} pages read</span>}
          </h3>
          <ul className="ccrm-findings">
            {findings.filter((f) => showGood || f.level !== 'good').map((f) => <FindingRow key={f.key} finding={f} />)}
          </ul>
          {findings.some((f) => f.level === 'good') && (
            <button className="ccrm-link" onClick={() => setShowGood((v) => !v)}>{showGood ? 'Hide what is fine' : 'Show what is fine too'}</button>
          )}
          {o.pages.length > 0 && (
            <details className="ccrm-details">
              <summary>Pages read ({o.pages.length})</summary>
              <ul className="ccrm-plainlist ccrm-small">
                {o.pages.map((p) => <li key={p.id}><ExternalLink url={p.url} text={p.title ?? p.url} /></li>)}
              </ul>
            </details>
          )}
        </>
      )}
      {!o.checks && !reading && o.crawl.step.status !== 'failed' && <p className="ccrm-muted">The website has not been read yet.</p>}
    </Panel>
  );
}

function FindingRow({ finding }: { finding: WebsiteFinding }) {
  return (
    <li className={`ccrm-finding ccrm-finding--${finding.level}`}>
      <span className="ccrm-finding__level">{LEVEL_LABEL[finding.level]}</span>
      <div>
        <strong>{finding.title}</strong>
        <div className="ccrm-muted ccrm-small">{finding.detail}</div>
        {finding.pages.length > 0 && (
          <details className="ccrm-small">
            <summary>{finding.pages.length === 1 ? '1 page' : `${finding.pages.length} pages`}</summary>
            <ul className="ccrm-plainlist">{finding.pages.map((u) => <li key={u}><ExternalLink url={u} text={u} /></li>)}</ul>
          </details>
        )}
      </div>
    </li>
  );
}

function scoreClass(score: number | null): string {
  if (score === null) return '';
  return score >= 90 ? 'is-good' : score >= 50 ? 'is-average' : 'is-poor';
}

function SpeedCard({ audit }: { audit: SpeedAudit }) {
  const scores: [string, number | null][] = [
    ['Performance', audit.performance],
    ['Accessibility', audit.accessibility],
    ['Best practices', audit.best_practices],
    ['SEO', audit.seo],
  ];
  const metrics = Object.entries(audit.metrics ?? {}).filter(([k, v]) => k !== 'field_overall' && typeof v === 'object') as [string, { title: string; display: string | null }][];
  const safeShot = audit.screenshot && /^data:image\/(jpeg|png|webp);base64,/.test(audit.screenshot) ? audit.screenshot : null;
  return (
    <div className="ccrm-speed__card">
      <h4>{audit.kind === 'mobile' ? 'Phone' : 'Computer'}</h4>
      <div className="ccrm-speed__scores">
        {scores.map(([name, value]) => (
          <div key={name} className={`ccrm-score ${scoreClass(value)}`}>
            <span className="ccrm-score__value">{value ?? '–'}</span>
            <span className="ccrm-score__label">{name}</span>
          </div>
        ))}
      </div>
      {safeShot && <img className="ccrm-speed__shot" src={safeShot} alt={`How the page looks on a ${audit.kind === 'mobile' ? 'phone' : 'computer'}`} />}
      {metrics.length > 0 && (
        <dl className="ccrm-speed__metrics ccrm-small">
          {metrics.map(([k, m]) => <div key={k}><dt>{m.title}</dt><dd>{m.display ?? '–'}</dd></div>)}
        </dl>
      )}
      {(audit.findings ?? []).length > 0 && (
        <details className="ccrm-small">
          <summary>Main things to fix ({audit.findings!.length})</summary>
          <ul className="ccrm-plainlist">{audit.findings!.map((f) => <li key={f.id}>{f.title}{f.display && <span className="ccrm-muted"> · {f.display}</span>}</li>)}</ul>
        </details>
      )}
    </div>
  );
}
