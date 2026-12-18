import { DragEvent, FormEvent, useMemo, useState } from 'react';
import { get, getPage, send } from '../api';
import { useLoad } from '../components';
import { can } from '../config';
import { navigate } from '../router';
import { Client, Deal, formatMoney, Pipeline, Stage } from '../types';
import { NewDealForm } from './ClientDetail';

/** Kanban board of the default pipeline. Drag a card to another column (or within one) to move it. */
export function Deals() {
  const pipelines = useLoad(() => get<Pipeline[]>('pipelines'), []);
  const pipeline = pipelines.data?.[0];
  const deals = useLoad(
    () => (pipeline ? get<Deal[]>(`deals?pipeline_id=${pipeline.id}`) : Promise.resolve([] as Deal[])),
    [pipeline?.id]
  );
  const clients = useLoad(() => getPage<Client>('clients?per_page=200').then((p) => p.items), []);
  const [search, setSearch] = useState('');
  const [adding, setAdding] = useState(false);
  const [dragId, setDragId] = useState<string | null>(null);
  const [pendingLost, setPendingLost] = useState<{ deal: Deal; stage: Stage; position: number } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const writable = can('ccrm_clients_write');

  const byStage = useMemo(() => {
    const map = new Map<string, Deal[]>();
    const q = search.trim().toLowerCase();
    for (const d of deals.data ?? []) {
      if (q && !`${d.title} ${d.client_name ?? ''}`.toLowerCase().includes(q)) continue;
      map.set(d.stage_id, [...(map.get(d.stage_id) ?? []), d]);
    }
    for (const list of map.values()) list.sort((a, b) => a.position - b.position);
    return map;
  }, [deals.data, search]);

  async function move(deal: Deal, stage: Stage, position: number, lostReason?: string) {
    setError(null);
    try {
      await send('POST', `deals/${deal.id}/move`, { stage_id: stage.id, position, ...(lostReason ? { lost_reason: lostReason } : {}) });
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not move the deal.');
    }
    deals.reload();
  }

  function onDrop(e: DragEvent, stage: Stage, position: number) {
    e.preventDefault();
    e.stopPropagation();
    const deal = deals.data?.find((d) => d.id === dragId);
    setDragId(null);
    if (!deal) return;
    if (stage.kind === 'lost' && deal.stage_id !== stage.id) {
      setPendingLost({ deal, stage, position });
      return;
    }
    void move(deal, stage, position);
  }

  if (pipelines.error) return <p className="ccrm-error">{pipelines.error}</p>;
  if (!pipeline) return <p className="ccrm-muted">Loading…</p>;

  return (
    <section className="ccrm-screen ccrm-screen--wide">
      <header className="ccrm-screen__header">
        <h1>Deals</h1>
        {writable && !adding && <button className="ccrm-button ccrm-button--primary" onClick={() => setAdding(true)}>New deal</button>}
      </header>
      <div className="ccrm-filters">
        <input type="search" placeholder="Filter by deal or client" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Filter deals" />
      </div>
      {adding && (
        <div className="ccrm-card">
          <NewDealForm
            clients={clients.data ?? []}
            pipelines={pipelines.data ?? []}
            onCancel={() => setAdding(false)}
            onCreated={() => { setAdding(false); deals.reload(); }}
          />
        </div>
      )}
      {(error ?? deals.error) && <p className="ccrm-error" role="alert">{error ?? deals.error}</p>}
      {pendingLost && (
        <LostReasonForm
          deal={pendingLost.deal}
          onCancel={() => setPendingLost(null)}
          onConfirm={(reason) => {
            const p = pendingLost;
            setPendingLost(null);
            void move(p.deal, p.stage, p.position, reason);
          }}
        />
      )}
      <div className="ccrm-board">
        {pipeline.stages.map((stage) => {
          const list = byStage.get(stage.id) ?? [];
          const total = totals(list);
          return (
            <div
              key={stage.id}
              className={`ccrm-board__column ccrm-board__column--${stage.kind}`}
              onDragOver={(e) => writable && e.preventDefault()}
              onDrop={(e) => onDrop(e, stage, list.length)}
            >
              <header>
                <strong>{stage.name}</strong>
                <span className="ccrm-muted">{list.length}</span>
                {total && <div className="ccrm-muted ccrm-small">{total}</div>}
              </header>
              {list.map((deal, index) => (
                <article
                  key={deal.id}
                  className={`ccrm-deal${dragId === deal.id ? ' is-dragging' : ''}`}
                  draggable={writable}
                  onDragStart={(e) => { setDragId(deal.id); e.dataTransfer.effectAllowed = 'move'; }}
                  onDragEnd={() => setDragId(null)}
                  onDragOver={(e) => writable && e.preventDefault()}
                  onDrop={(e) => onDrop(e, stage, index)}
                >
                  <div className="ccrm-deal__title">{deal.title}</div>
                  <a
                    href={`/app/clients/${deal.client_id}`}
                    className="ccrm-muted"
                    onClick={(e) => { e.preventDefault(); navigate(`/clients/${deal.client_id}`); }}
                  >
                    {deal.client_name ?? 'Client'}
                  </a>
                  <div className="ccrm-deal__meta">
                    <span>{formatMoney(deal.value)}</span>
                    {deal.expected_close && <span className="ccrm-muted">{deal.expected_close}</span>}
                  </div>
                  {deal.lost_reason && <div className="ccrm-muted ccrm-small">{deal.lost_reason}</div>}
                  {writable && (
                    <select
                      className="ccrm-deal__move"
                      aria-label="Move to stage"
                      value={deal.stage_id}
                      onChange={(e) => {
                        const target = pipeline.stages.find((s) => s.id === e.target.value);
                        if (!target) return;
                        const end = (byStage.get(target.id) ?? []).length;
                        if (target.kind === 'lost') setPendingLost({ deal, stage: target, position: end });
                        else void move(deal, target, end);
                      }}
                    >
                      {pipeline.stages.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </select>
                  )}
                </article>
              ))}
            </div>
          );
        })}
      </div>
    </section>
  );
}

/** Sums values per currency, e.g. "$12,000.00 · 1,500,000 FCFA". */
function totals(deals: Deal[]): string {
  const sums = new Map<string, number>();
  for (const d of deals) {
    if (d.value) sums.set(d.value.currency, (sums.get(d.value.currency) ?? 0) + d.value.amount_minor);
  }
  return [...sums.entries()]
    .map(([currency, minor]) => formatMoney({ amount_minor: minor, currency, amount: '' }))
    .join(' · ');
}

function LostReasonForm({ deal, onCancel, onConfirm }: { deal: Deal; onCancel: () => void; onConfirm: (reason: string) => void }) {
  const [reason, setReason] = useState('');
  function submit(e: FormEvent) {
    e.preventDefault();
    onConfirm(reason.trim());
  }
  return (
    <form className="ccrm-card ccrm-form" onSubmit={submit}>
      <h2>Mark “{deal.title}” as lost</h2>
      <label className="ccrm-field ccrm-field--wide">
        <span>Why was it lost? (optional, helps spot patterns later)</span>
        <input autoFocus value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Went with a cheaper agency" />
      </label>
      <div className="ccrm-form__actions">
        <button type="button" className="ccrm-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="ccrm-button ccrm-button--primary">Mark as lost</button>
      </div>
    </form>
  );
}
