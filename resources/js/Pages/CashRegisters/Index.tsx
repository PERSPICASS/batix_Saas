import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import PaginationLinks from '@/Components/PaginationLinks';
import { useShopSettings } from '@/Components/Currency';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';
import { FileBarChart, Plus } from 'lucide-react';

interface SessionRow {
    id: number;
    register: { id: number; name: string } | null;
    opened_by_name: string | null;
    opened_at: string;
    opening_float: number;
    closed_at: string | null;
    closed_by_name: string | null;
    expected_cash: number | null;
    counted_cash: number | null;
}

interface Register {
    id: number;
    name: string;
    is_active: boolean;
}

interface Props {
    sessions: { data: SessionRow[]; links: { url: string | null; label: string; active: boolean }[] };
    registers: Register[];
    canManage: boolean;
}

const card = 'rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5';
const dateTime = (iso: string) => new Date(iso).toLocaleString([], { dateStyle: 'short', timeStyle: 'short' });

export default function CashRegistersIndex({ sessions, registers, canManage }: Props) {
    const { t } = useLocale();
    const route = useRoute();
    const { formatCurrency } = useShopSettings();
    const { data, setData, post, processing, errors, reset } = useForm({ name: '' });

    const add = (e: FormEvent) => {
        e.preventDefault();
        post(route('cash-registers.store'), { preserveScroll: true, onSuccess: () => reset() });
    };

    const toggle = (r: Register) =>
        router.patch(route('cash-registers.update', { register: r.id }), { name: r.name, is_active: !r.is_active }, { preserveScroll: true });

    return (
        <AuthenticatedLayout header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{t.cashRegister.history}</h1>}>
            <Head title={t.cashRegister.history} />

            {canManage && (
                <div className="mb-4 flex justify-end">
                    <Link href={route('cash-registers.z-report')} className="inline-flex items-center gap-2 rounded-lg bg-amber-300 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-amber-200">
                        <FileBarChart className="size-4" />
                        {t.cashRegister.zReport}
                    </Link>
                </div>
            )}

            <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
                <section className={`${card} overflow-x-auto p-0`}>
                    {sessions.data.length === 0 ? (
                        <p className="p-10 text-center text-sm text-slate-500 dark:text-slate-400">{t.cashRegister.noSessions}</p>
                    ) : (
                        <table className="min-w-full text-sm">
                            <thead className="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-slate-500 dark:border-white/10 dark:text-slate-400">
                                <tr>
                                    <th className="px-4 py-3">{t.cashRegister.register}</th>
                                    <th className="px-4 py-3">{t.cashRegister.openedAt}</th>
                                    <th className="px-4 py-3">{t.cashRegister.closedAt}</th>
                                    <th className="px-4 py-3 text-right">{t.cashRegister.expected}</th>
                                    <th className="px-4 py-3 text-right">{t.cashRegister.counted}</th>
                                    <th className="px-4 py-3 text-right">{t.cashRegister.difference}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 dark:divide-white/5">
                                {sessions.data.map((s) => {
                                    const diff = s.counted_cash !== null && s.expected_cash !== null
                                        ? Math.round((s.counted_cash - s.expected_cash) * 100) / 100 : null;
                                    return (
                                        <tr key={s.id} className="text-slate-700 hover:bg-gray-50 dark:text-slate-200 dark:hover:bg-white/5">
                                            <td className="px-4 py-3">
                                                <Link href={route('cash-registers.sessions.show', { session: s.id })} className="font-medium text-slate-900 hover:underline dark:text-white">
                                                    {s.register?.name ?? '—'}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-3">
                                                {dateTime(s.opened_at)}
                                                <span className="block text-xs text-slate-500 dark:text-slate-400">{s.opened_by_name}</span>
                                            </td>
                                            <td className="px-4 py-3">
                                                {s.closed_at ? (
                                                    <>
                                                        {dateTime(s.closed_at)}
                                                        <span className="block text-xs text-slate-500 dark:text-slate-400">{s.closed_by_name}</span>
                                                    </>
                                                ) : (
                                                    <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-400/15 dark:text-emerald-300">
                                                        {t.cashRegister.openNow}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right tabular-nums">{s.expected_cash !== null ? formatCurrency(s.expected_cash) : '—'}</td>
                                            <td className="px-4 py-3 text-right tabular-nums">{s.counted_cash !== null ? formatCurrency(s.counted_cash) : '—'}</td>
                                            <td className={`px-4 py-3 text-right font-semibold tabular-nums ${diff === null ? '' : diff === 0 ? 'text-emerald-600 dark:text-emerald-300' : 'text-rose-600 dark:text-rose-300'}`}>
                                                {diff === null ? '—' : `${diff > 0 ? '+' : ''}${formatCurrency(diff)}`}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    )}
                    <div className="p-4"><PaginationLinks links={sessions.links} /></div>
                </section>

                <aside className={`${card} h-fit space-y-4`}>
                    <h2 className="font-semibold text-slate-900 dark:text-white">{t.cashRegister.registers}</h2>
                    <ul className="divide-y divide-gray-100 dark:divide-white/5">
                        {registers.map((r) => (
                            <li key={r.id} className="flex items-center justify-between gap-2 py-2.5 text-sm">
                                <span className={r.is_active ? 'text-slate-900 dark:text-white' : 'text-slate-400 line-through'}>{r.name}</span>
                                {canManage ? (
                                    <button type="button" onClick={() => toggle(r)} className="text-xs text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white">
                                        {r.is_active ? t.cashRegister.deactivate : t.cashRegister.activate}
                                    </button>
                                ) : (
                                    <span className="text-xs text-slate-500">{r.is_active ? t.cashRegister.active : t.cashRegister.inactive}</span>
                                )}
                            </li>
                        ))}
                    </ul>
                    {canManage && (
                        <form onSubmit={add} className="space-y-2">
                            <div className="flex gap-2">
                                <input
                                    type="text"
                                    required
                                    maxLength={60}
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    placeholder={t.cashRegister.registerName}
                                    className="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-slate-950 dark:text-white"
                                />
                                <button type="submit" disabled={processing} aria-label={t.cashRegister.addRegister} title={t.cashRegister.addRegister}
                                    className="rounded-lg bg-amber-300 px-3 text-slate-950 hover:bg-amber-200 disabled:opacity-40">
                                    <Plus className="size-4" />
                                </button>
                            </div>
                            {errors.name && <p className="text-xs text-rose-600 dark:text-rose-300">{errors.name}</p>}
                        </form>
                    )}
                </aside>
            </div>
        </AuthenticatedLayout>
    );
}
