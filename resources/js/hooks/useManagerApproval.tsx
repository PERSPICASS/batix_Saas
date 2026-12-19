import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import axios from 'axios';
import { Delete, ShieldCheck } from 'lucide-react';
import { FormEvent, ReactNode, useEffect, useRef, useState } from 'react';

export type ApprovalAction = 'discount' | 'return' | 'cash_out' | 'remove_line' | 'close_difference';

/**
 * Ce que rend une demande : le jeton à joindre à la requête, `null` quand ce vendeur
 * n'a pas besoin de validation (gérant, administrateur), `undefined` s'il a renoncé.
 */
export type ApprovalResult = string | null | undefined;

interface Pending {
    action: ApprovalAction;
    context: string;
    resolve: (result: ApprovalResult) => void;
}

/**
 * La validation par le gérant (ManagerApproval côté serveur) : `request()` ouvre la
 * saisie du code PIN et se résout avec un jeton à usage unique. `prompt` est la saisie
 * elle-même, à afficher là où l'appelant le veut : dans sa propre fenêtre, plutôt qu'une
 * fenêtre de plus par-dessus.
 */
export function useManagerApproval(needed: boolean, shopId: number) {
    const [pending, setPending] = useState<Pending | null>(null);

    const request = (action: ApprovalAction, context = ''): Promise<ApprovalResult> => {
        if (!needed) return Promise.resolve(null);
        return new Promise((resolve) => setPending({ action, context, resolve }));
    };

    const finish = (result: ApprovalResult) => {
        pending?.resolve(result);
        setPending(null);
    };

    const prompt: ReactNode = pending ? (
        <PinPrompt
            key={`${pending.action}-${pending.context}`}
            action={pending.action}
            context={pending.context}
            shopId={shopId}
            onApproved={(token) => finish(token)}
            onCancel={() => finish(undefined)}
        />
    ) : null;

    return { request, pending: pending !== null, prompt, cancel: () => finish(undefined) };
}

function PinPrompt({ action, context, shopId, onApproved, onCancel }: {
    action: ApprovalAction;
    context: string;
    shopId: number;
    onApproved: (token: string) => void;
    onCancel: () => void;
}) {
    const { t } = useLocale();
    const route = useRoute();
    const [pin, setPin] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        inputRef.current?.focus();
    }, []);

    const submit = async (e?: FormEvent) => {
        e?.preventDefault();
        if (pin.length < 4 || busy) return;
        setBusy(true);
        setError(null);
        try {
            const { data } = await axios.post(route('approvals.store'), { pin, action, shop_id: shopId, context: context.slice(0, 120) });
            onApproved(data.token);
        } catch (err) {
            const status = axios.isAxiosError(err) ? err.response?.status : undefined;
            setError(status === 429 ? t.cashRegister.pinTooMany : status === 422 ? t.cashRegister.pinWrong : t.cashRegister.pinFailed);
            setPin('');
            inputRef.current?.focus();
        } finally {
            setBusy(false);
        }
    };

    const press = (key: string) => setPin((p) => (key === 'back' ? p.slice(0, -1) : p.length >= 6 ? p : p + key));

    return (
        <form onSubmit={submit} className="space-y-4 text-slate-100">
            <div className="flex items-start gap-3">
                <ShieldCheck className="mt-0.5 size-6 shrink-0 text-amber-300" />
                <div>
                    <p className="font-semibold">{t.cashRegister.approvalTitle}</p>
                    <p className="text-sm text-slate-400">
                        {t.cashRegister.approvalActions[action]}
                        {context && <> · <span className="text-slate-300">{context}</span></>}
                    </p>
                </div>
            </div>
            <input
                ref={inputRef}
                type="password"
                inputMode="numeric"
                autoComplete="off"
                maxLength={6}
                value={pin}
                onChange={(e) => setPin(e.target.value.replace(/\D/g, '').slice(0, 6))}
                aria-label={t.cashRegister.pinLabel}
                placeholder="••••"
                className="w-full rounded-xl border-2 border-amber-300/70 bg-slate-950 px-4 py-3 text-center text-3xl tracking-[0.5em] text-white placeholder-slate-600 focus:border-amber-300 focus:outline-none focus:ring-0"
            />
            <div className="grid grid-cols-3 gap-2">
                {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((k) => (
                    <button key={k} type="button" onClick={() => press(k)} className="rounded-xl border border-white/10 bg-white/5 py-3 text-xl font-semibold hover:bg-white/10">{k}</button>
                ))}
                <span />
                <button type="button" onClick={() => press('0')} className="rounded-xl border border-white/10 bg-white/5 py-3 text-xl font-semibold hover:bg-white/10">0</button>
                <button type="button" onClick={() => press('back')} aria-label="⌫" className="flex items-center justify-center rounded-xl border border-white/10 bg-white/5 py-3 hover:bg-white/10">
                    <Delete className="size-6" />
                </button>
            </div>
            {error && <p className="rounded-xl border border-rose-400/30 bg-rose-500/10 px-4 py-2 text-sm text-rose-300">{error}</p>}
            <div className="flex gap-2">
                <button type="button" onClick={onCancel} className="flex-1 rounded-xl border border-white/15 py-3 font-semibold text-slate-200 hover:bg-white/10">
                    {t.common.actions.cancel}
                </button>
                <button type="submit" disabled={pin.length < 4 || busy} className="flex-1 rounded-xl bg-amber-300 py-3 font-bold text-slate-950 hover:bg-amber-200 disabled:opacity-40">
                    {busy ? t.common.actions.processing : t.cashRegister.approve}
                </button>
            </div>
        </form>
    );
}
