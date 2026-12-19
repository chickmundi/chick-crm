import { FinanceSettingsPanel } from './Finance';
import qrcode from 'qrcode-generator';
import { FormEvent, useState } from 'react';
import { ApiError, get, send } from '../api';
import { Field, Panel, useLoad } from '../components';
import { can, config } from '../config';

export interface TwoFactorStatus {
  enabled: boolean;
  required: boolean;
  backup_codes_left: number;
}

/** Account security: two-step login for the signed-in user, and (for the owner) the site-wide rule. */
export function Account({ forced, onChange }: { forced?: boolean; onChange?: () => void }) {
  const status = useLoad(() => get<TwoFactorStatus>('me/two-factor'), []);
  const refresh = () => { status.reload(); onChange?.(); };

  return (
    <section className="ccrm-screen">
      <header className="ccrm-screen__header">
        <div>
          <h1>Settings & security</h1>
          <p className="ccrm-muted">Signed in as {config.user.name}</p>
        </div>
      </header>
      {forced && (
        <p className="ccrm-error" role="alert">
          Two-step login is required on this CRM. Set it up below to open the rest of the app.
        </p>
      )}
      {status.error && <p className="ccrm-error">{status.error}</p>}
      {status.data && <TwoFactorPanel status={status.data} onChange={refresh} />}
      {can('ccrm_settings_manage') && status.data && <SiteSecurityPanel myStatus={status.data} />}
      <ClaudePanel />
      {can('ccrm_settings_manage') && <FinanceSettingsPanel />}
      {can('ccrm_settings_manage') && <IntegrationsPanel />}
    </section>
  );
}

function TwoFactorPanel({ status, onChange }: { status: TwoFactorStatus; onChange: () => void }) {
  const [setup, setSetup] = useState<{ secret: string; uri: string } | null>(null);
  const [codes, setCodes] = useState<string[] | null>(null);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [mode, setMode] = useState<'disable' | 'regenerate' | null>(null);

  async function run<T>(call: () => Promise<T>): Promise<T | null> {
    setError(null);
    try {
      return await call();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fields.code ?? e.message) : 'Something went wrong.');
      return null;
    }
  }

  async function start() {
    const result = await run(() => send<{ secret: string; uri: string }>('POST', 'me/two-factor/setup'));
    if (result) { setSetup(result); setCode(''); }
  }

  async function confirm(e: FormEvent) {
    e.preventDefault();
    const result = await run(() => send<{ backup_codes: string[] }>('POST', 'me/two-factor/confirm', { code }));
    if (result) { setCodes(result.backup_codes); setSetup(null); setCode(''); onChange(); }
  }

  async function submitMode(e: FormEvent) {
    e.preventDefault();
    if (mode === 'disable') {
      if (await run(() => send('POST', 'me/two-factor/disable', { code })) !== null) { setMode(null); setCode(''); onChange(); }
    } else if (mode === 'regenerate') {
      const result = await run(() => send<{ backup_codes: string[] }>('POST', 'me/two-factor/backup-codes', { code }));
      if (result) { setCodes(result.backup_codes); setMode(null); setCode(''); onChange(); }
    }
  }

  return (
    <Panel title="Two-step login">
      {codes && <BackupCodeList codes={codes} onDone={() => setCodes(null)} />}
      {!codes && !status.enabled && !setup && (
        <>
          <p>
            After your password, the CRM will also ask for a 6-digit code from an authenticator app on your phone
            (Google Authenticator, Microsoft Authenticator, 1Password or similar). Someone who learns your password still can't get in.
          </p>
          <button className="ccrm-button ccrm-button--primary" onClick={() => void start()}>Set up two-step login</button>
        </>
      )}
      {setup && (
        <form className="ccrm-form ccrm-subform" onSubmit={confirm}>
          <ol className="ccrm-steps">
            <li>Open your authenticator app and add an account by scanning this code.</li>
          </ol>
          <img className="ccrm-qr" src={qrDataUrl(setup.uri)} alt="QR code to add Chick CRM to your authenticator app" width={200} height={200} />
          <p className="ccrm-muted ccrm-small">Can't scan? Enter this key by hand: <code className="ccrm-secret">{setup.secret.match(/.{1,4}/g)?.join(' ')}</code></p>
          <ol className="ccrm-steps" start={2}>
            <li>Type the 6-digit code the app shows.</li>
          </ol>
          <Field label="Code from the app">
            <input value={code} onChange={(e) => setCode(e.target.value)} inputMode="numeric" autoComplete="one-time-code" autoFocus />
          </Field>
          {error && <p className="ccrm-error" role="alert">{error}</p>}
          <div className="ccrm-form__actions">
            <button type="button" className="ccrm-button" onClick={() => setSetup(null)}>Cancel</button>
            <button type="submit" className="ccrm-button ccrm-button--primary" disabled={code.replace(/\s/g, '').length !== 6}>Turn on</button>
          </div>
        </form>
      )}
      {!codes && status.enabled && (
        <>
          <p><span className="ccrm-badge ccrm-badge--ok">On</span> You'll be asked for a code each time you sign in.</p>
          <p className={status.backup_codes_left <= 2 ? 'ccrm-error' : 'ccrm-muted'}>
            {status.backup_codes_left} backup code{status.backup_codes_left === 1 ? '' : 's'} left.
          </p>
          {mode ? (
            <form className="ccrm-form ccrm-subform" onSubmit={submitMode}>
              <Field label={mode === 'disable' ? 'Enter a code from your app (or a backup code) to turn this off' : 'Enter a current code from your app'}>
                <input value={code} onChange={(e) => setCode(e.target.value)} autoComplete="one-time-code" autoFocus />
              </Field>
              {error && <p className="ccrm-error" role="alert">{error}</p>}
              <div className="ccrm-form__actions">
                <button type="button" className="ccrm-button" onClick={() => { setMode(null); setError(null); }}>Cancel</button>
                <button type="submit" className="ccrm-button ccrm-button--primary">{mode === 'disable' ? 'Turn off' : 'Make new backup codes'}</button>
              </div>
            </form>
          ) : (
            <div className="ccrm-form__row">
              <button className="ccrm-button" onClick={() => setMode('regenerate')}>New backup codes</button>
              {!status.required && <button className="ccrm-link" onClick={() => setMode('disable')}>Turn off two-step login</button>}
            </div>
          )}
        </>
      )}
      {error && !setup && !mode && <p className="ccrm-error" role="alert">{error}</p>}
    </Panel>
  );
}

function BackupCodeList({ codes, onDone }: { codes: string[]; onDone: () => void }) {
  const [copied, setCopied] = useState(false);
  return (
    <div className="ccrm-subform">
      <p><strong>Save these backup codes now.</strong> Each one works once, if you lose your phone. They won't be shown again.</p>
      <ul className="ccrm-codes">{codes.map((c) => <li key={c}><code>{c}</code></li>)}</ul>
      <div className="ccrm-form__actions">
        <button className="ccrm-button" onClick={() => { void navigator.clipboard?.writeText(codes.join('\n')).then(() => setCopied(true)); }}>
          {copied ? 'Copied' : 'Copy codes'}
        </button>
        <button className="ccrm-button ccrm-button--primary" onClick={onDone}>I saved them</button>
      </div>
    </div>
  );
}

function SiteSecurityPanel({ myStatus }: { myStatus: TwoFactorStatus }) {
  const settings = useLoad(() => get<{ two_factor_required: boolean }>('settings/security'), []);
  const [error, setError] = useState<string | null>(null);

  async function toggle(required: boolean) {
    setError(null);
    try {
      await send('PATCH', 'settings/security', { two_factor_required: required });
      settings.reload();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fields.two_factor_required ?? e.message) : 'Could not save.');
    }
  }

  return (
    <Panel title="Rules for everyone">
      {settings.data && (
        <label className="ccrm-check">
          <input
            type="checkbox"
            checked={settings.data.two_factor_required}
            disabled={!myStatus.enabled && !settings.data.two_factor_required}
            onChange={(e) => void toggle(e.target.checked)}
          />
          Require two-step login for every CRM user
        </label>
      )}
      <p className="ccrm-muted ccrm-small">
        {myStatus.enabled
          ? 'Users without it will have to set it up before they can see any CRM data.'
          : 'Turn it on for your own account first.'}
      </p>
      {error && <p className="ccrm-error">{error}</p>}
    </Panel>
  );
}

function qrDataUrl(text: string): string {
  const qr = qrcode(0, 'M');
  qr.addData(text);
  qr.make();
  return qr.createDataURL(5, 4);
}

type KeyStatus = { configured: boolean; source: 'constant' | 'settings' | null };
interface Integrations {
  pagespeed: KeyStatus;
  places: KeyStatus;
}

const KEY_HELP: Record<keyof Integrations, { title: string; text: string; off: string }> = {
  places: {
    title: 'Google Places key (business lookup)',
    text: 'Lets the CRM find a business on Google Maps from its name and fill in the client (phone, address, website, hours). '
      + 'In Google Cloud Console, enable the "Places API (New)" and create a key. Google asks for a billing account, but about '
      + '1,000 lookups a month are free; set a daily quota of 30 requests on the API so it can never cost anything.',
    off: 'No key yet: businesses are not looked up on Google.',
  },
  pagespeed: {
    title: 'Google PageSpeed key (website speed)',
    text: 'Used to measure a prospect\'s website speed. It is free: in Google Cloud Console, enable the "PageSpeed Insights API" '
      + 'and create a key (the same key as above works if both APIs are enabled).',
    off: 'No key yet: speed scores are off.',
  },
};

/** Free service keys. A saved key is never shown again: the CRM only says whether one is set. */
function IntegrationsPanel() {
  const settings = useLoad(() => get<Integrations>('settings/integrations'), []);
  return (
    <Panel title="Free Google services">
      <p className="ccrm-muted ccrm-small">Keys stay on the server, encrypted, and are never shown again.</p>
      {settings.data && (['places', 'pagespeed'] as const).map((service) => (
        <KeyField key={service} service={service} status={settings.data![service]} onSaved={settings.reload} />
      ))}
    </Panel>
  );
}

function KeyField({ service, status, onSaved }: { service: keyof Integrations; status: KeyStatus; onSaved: () => void }) {
  const [key, setKey] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const help = KEY_HELP[service];
  const field = `${service}_key`;

  async function save(value: string) {
    setError(null);
    setSaved(false);
    try {
      await send('PATCH', 'settings/integrations', { [field]: value });
      setKey('');
      setSaved(true);
      onSaved();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fields[field] ?? e.message) : 'Could not save.');
    }
  }

  return (
    <div className="ccrm-keyfield">
      <h3 className="ccrm-subhead">{help.title}</h3>
      <p className="ccrm-muted ccrm-small">{help.text}</p>
      <p className="ccrm-small">
        {status.source === 'constant' && 'A key is set in wp-config.php.'}
        {status.source === 'settings' && 'A key is saved.'}
        {status.source === null && help.off}
      </p>
      {status.source !== 'constant' && (
        <form className="ccrm-form__row" onSubmit={(e: FormEvent) => { e.preventDefault(); void save(key.trim()); }}>
          <input type="password" autoComplete="off" spellCheck={false} value={key} onChange={(e) => setKey(e.target.value)}
            placeholder={status.configured ? 'Paste a new key to replace it' : 'Paste the key'} aria-label={help.title} />
          <button type="submit" className="ccrm-button ccrm-button--primary" disabled={key.trim() === ''}>Save key</button>
          {status.configured && <button type="button" className="ccrm-button" onClick={() => void save('')}>Remove key</button>}
        </form>
      )}
      {saved && <p className="ccrm-small" role="status">Saved.</p>}
      {error && <p className="ccrm-error">{error}</p>}
    </div>
  );
}

interface Connections {
  mcp_url: string;
  connections: { id: string; client_name: string | null; created_at: string; last_used_at: string | null }[];
}

function when(utc: string | null): string {
  return utc ? new Date(utc.replace(' ', 'T') + 'Z').toLocaleString() : 'never';
}

/** Connect Claude (claude.ai, Desktop, mobile or Claude Code) to the CRM through MCP, and disconnect it. */
function ClaudePanel() {
  const data = useLoad(() => get<Connections>('me/connections'), []);
  const [copied, setCopied] = useState(false);

  async function revoke(id: string) {
    await send('DELETE', `me/connections/${id}`);
    data.reload();
  }

  if (!data.data) return null;
  const d = data.data;
  return (
    <Panel title="Connect Claude">
      <p className="ccrm-small">Use your own Claude plan to research businesses in the CRM, at no extra cost.</p>
      <ol className="ccrm-small ccrm-steps-list">
        <li>In Claude, open Settings, then Connectors, and choose "Add custom connector".</li>
        <li>
          Name it "Chick CRM" and paste this address:{' '}
          <code className="ccrm-code">{d.mcp_url}</code>{' '}
          <button type="button" className="ccrm-link" onClick={() => { void navigator.clipboard?.writeText(d.mcp_url); setCopied(true); }}>{copied ? 'Copied' : 'Copy'}</button>
        </li>
        <li>Click Connect, sign in to the CRM, and allow access.</li>
        <li>In a chat, ask for example: "Research Boulangerie X in Trois-Rivières with Chick CRM".</li>
      </ol>
      <p className="ccrm-muted ccrm-small">Claude works as you, with your permissions. It can start research and send results, but every fact still waits for your review.</p>
      <h3 className="ccrm-subhead">Connected apps</h3>
      {d.connections.length === 0 && <p className="ccrm-muted ccrm-small">None yet.</p>}
      <ul className="ccrm-list">
        {d.connections.map((c) => (
          <li key={c.id} className="ccrm-list__item">
            <div>
              <strong>{c.client_name ?? 'App'}</strong>
              <div className="ccrm-muted ccrm-small">Connected {when(c.created_at)} · last used {when(c.last_used_at)}</div>
            </div>
            <div className="ccrm-list__actions"><button className="ccrm-link" onClick={() => void revoke(c.id)}>Disconnect</button></div>
          </li>
        ))}
      </ul>
    </Panel>
  );
}
