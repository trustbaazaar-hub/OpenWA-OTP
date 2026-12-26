import { useEffect, useState, type FormEvent } from 'react';
import type { GatewaySettings, SenderInfo, SenderPoolSnapshot } from '../types';

interface SenderAuthViewProps {
  pool: SenderPoolSnapshot;
  settings: GatewaySettings;
  onAddSender: (label: string, phone: string) => Promise<void>;
  onRepairSender: (senderId: string, phone: string) => Promise<void>;
  onTogglePause: (sender: SenderInfo) => Promise<void>;
  onRequestDeleteSender: (sender: SenderInfo) => void;
  onSaveSettings: (patch: Partial<GatewaySettings>) => Promise<void>;
  onCopied: (msg: string) => void;
}

export function SenderAuthView({ pool, settings, onSaveSettings }: SenderAuthViewProps) {
  const [cooldown, setCooldown] = useState(String(settings.recipientCooldownSeconds));
  const [enabled, setEnabled] = useState(settings.ipAllowlistEnabled);
  const [ips, setIps] = useState(settings.ipAllowlist.join('\n'));
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    setCooldown(String(settings.recipientCooldownSeconds));
    setEnabled(settings.ipAllowlistEnabled);
    setIps(settings.ipAllowlist.join('\n'));
  }, [settings]);
  async function save(event: FormEvent) {
    event.preventDefault(); setBusy(true);
    try {
      await onSaveSettings({ recipientCooldownSeconds: Number(cooldown), ipAllowlistEnabled: enabled, ipAllowlist: ips.split(/[\n,]/).map(s => s.trim()).filter(Boolean) });
    } finally { setBusy(false); }
  }
  return (
    <div className="flex w-full min-w-0 flex-col gap-4">
      <section className="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs">
        <h2 className="text-[15px] font-semibold">Official WhatsApp Cloud API</h2>
        <p className="mt-2 text-sm text-zinc-700">{pool.provider === 'dev' ? 'Simulation only — no messages are delivered.' : pool.ready ? 'Provider configured — verify delivery with an authorized test number.' : 'Provider not configured yet.'}</p>
        <p className="mt-2 text-sm text-zinc-500">Configure the phone number ID, API version, access token and approved authentication template in private hosting environment variables. Never put credentials in Git or browser code. Unofficial pairing is disabled.</p>
      </section>
      <form onSubmit={save} className="flex flex-col gap-4 rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs">
        <h2 className="text-[15px] font-semibold">Verification security</h2>
        <label className="flex flex-col gap-1 text-sm">Recipient cooldown (seconds)
          <input type="number" min={60} max={600} required value={cooldown} onChange={e => setCooldown(e.target.value)} className="rounded-lg border border-zinc-300 px-3 py-2" />
        </label>
        <label className="flex gap-2 text-sm"><input type="checkbox" checked={enabled} onChange={e => setEnabled(e.target.checked)} /> Restrict API access to listed server IPs</label>
        {enabled && <label className="flex flex-col gap-1 text-sm">Allowed server IPs or CIDRs
          <textarea required rows={3} value={ips} onChange={e => setIps(e.target.value)} className="rounded-lg border border-zinc-300 px-3 py-2 font-mono" />
        </label>}
        <button disabled={busy} className="self-start rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{busy ? 'Saving…' : 'Save settings'}</button>
      </form>
    </div>
  );
}
