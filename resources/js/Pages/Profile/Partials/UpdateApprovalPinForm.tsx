import InputError from '@/Components/InputError';
import { useLocale } from '@/contexts/LocaleContext';
import { useRoute } from '@/utils/route';
import { useForm } from '@inertiajs/react';
import { FormEventHandler } from 'react';
import { CheckCircle, ShieldCheck } from 'lucide-react';

const field = 'mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-300 focus:outline-none focus:ring-1 focus:ring-amber-300 dark:border-white/15 dark:bg-slate-900/70 dark:text-slate-200';

/**
 * Le code PIN du gérant : tapé sur la caisse, il valide une remise au-delà du plafond, un
 * remboursement, une sortie de caisse ou une ligne retirée d'un ticket (ManagerApproval).
 */
export default function UpdateApprovalPinForm({ hasPin, className = '' }: { hasPin: boolean; className?: string }) {
    const { t } = useLocale();
    const route = useRoute();
    const P = t.cashRegister.pinForm;
    const { data, setData, put, processing, errors, reset, recentlySuccessful } = useForm({
        current_password: '',
        pin: '',
        pin_confirmation: '',
    });

    const save: FormEventHandler = (e) => {
        e.preventDefault();
        put(route('profile.approval-pin'), { preserveScroll: true, onSuccess: () => reset() });
    };

    const digits = (v: string) => v.replace(/\D/g, '').slice(0, 6);

    return (
        <section className={className}>
            <header className="mb-6">
                <h2 className="flex items-center gap-2 text-lg font-semibold text-slate-900 dark:text-white">
                    <ShieldCheck className="h-5 w-5 text-amber-300" />
                    {P.title}
                </h2>
                <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">{P.help}</p>
                <p className={`mt-2 text-sm font-medium ${hasPin ? 'text-emerald-500 dark:text-emerald-300' : 'text-orange-500 dark:text-orange-300'}`}>
                    {hasPin ? P.isSet : P.notSet}
                </p>
            </header>
            <form onSubmit={save} className="space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label htmlFor="pin" className="block text-sm font-medium text-slate-700 dark:text-slate-200">{P.pin}</label>
                        <input id="pin" type="password" inputMode="numeric" autoComplete="new-password" value={data.pin}
                            onChange={(e) => setData('pin', digits(e.target.value))} className={field} />
                        <InputError message={errors.pin} className="mt-1" />
                    </div>
                    <div>
                        <label htmlFor="pin_confirmation" className="block text-sm font-medium text-slate-700 dark:text-slate-200">{P.confirm}</label>
                        <input id="pin_confirmation" type="password" inputMode="numeric" autoComplete="new-password" value={data.pin_confirmation}
                            onChange={(e) => setData('pin_confirmation', digits(e.target.value))} className={field} />
                    </div>
                </div>
                <div>
                    <label htmlFor="pin_current_password" className="block text-sm font-medium text-slate-700 dark:text-slate-200">{P.password}</label>
                    <input id="pin_current_password" type="password" autoComplete="current-password" value={data.current_password}
                        onChange={(e) => setData('current_password', e.target.value)} className={field} />
                    <InputError message={errors.current_password} className="mt-1" />
                </div>
                <p className="text-xs text-slate-500 dark:text-slate-400">{P.emptyRemoves}</p>
                <div className="flex items-center gap-4">
                    <button type="submit" disabled={processing}
                        className="rounded-lg bg-amber-300 px-5 py-2.5 text-sm font-semibold text-slate-900 hover:bg-amber-200 disabled:opacity-50">
                        {P.save}
                    </button>
                    {recentlySuccessful && <span className="flex items-center gap-1 text-sm text-emerald-500"><CheckCircle className="size-4" />{P.saved}</span>}
                </div>
            </form>
        </section>
    );
}
