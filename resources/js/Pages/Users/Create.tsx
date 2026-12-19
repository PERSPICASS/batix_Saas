import { shopLabel } from '@/utils/shop';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { FormEventHandler, useState } from 'react';
import { Shield, Check, Mail, Info } from 'lucide-react';
import { useRoute } from '@/utils/route';
import { useLocale } from '@/contexts/LocaleContext';
import InputError from '@/Components/InputError';

interface Shop {
    id: number;
    name: string;
}

interface ModulePermission {
    module: string;
    can_view: boolean;
    can_create: boolean;
    can_edit: boolean;
    can_delete: boolean;
}

interface Props {
    shops: Shop[];
    currentUserRole: string;
    // Les rôles que le serveur acceptera (UserController::assignableRoles).
    assignableRoles: string[];
    // Modules cochés d'office pour chaque rôle (UserPermission::defaultsForRole).
    roleDefaults: Record<string, ModulePermission[]>;
    modules: Record<string, string>;
}

const ROLE_KEYS = ['staff', 'cashier', 'stock_manager', 'billing_clerk', 'manager', 'admin', 'super_admin', 'admin_platforme'];

export default function UsersCreate({ shops, currentUserRole, assignableRoles, roleDefaults, modules }: Props) {
    const { t } = useLocale();
    const route = useRoute();
    // Propriétaire et co-gérant choisissent la boutique ; un manager rattache à la sienne.
    const canPickShop = currentUserRole === 'super_admin' || currentUserRole === 'admin';

    const { data, setData, post, processing, errors } = useForm({
        name: '',
        email: '',
        shop_id: '',
        role: 'staff',
        is_active: true,
        permissions: (roleDefaults.staff ?? []) as ModulePermission[],
    });

    const [selectedModules, setSelectedModules] = useState<string[]>((roleDefaults.staff ?? []).map((p) => p.module));

    // Choisir un rôle coche ses modules par défaut ; le propriétaire ajuste ensuite.
    const changeRole = (role: string) => {
        const defaults = roleDefaults[role] ?? [];
        setData((current) => ({ ...current, role, permissions: defaults }));
        setSelectedModules(defaults.map((p) => p.module));
    };

    const toggleModule = (moduleKey: string) => {
        const isSelected = selectedModules.includes(moduleKey);
        const newSelected = isSelected
            ? selectedModules.filter((m) => m !== moduleKey)
            : [...selectedModules, moduleKey];
        setSelectedModules(newSelected);
        const newPermissions = isSelected
            ? data.permissions.filter((p) => p.module !== moduleKey)
            : [...data.permissions, { module: moduleKey, can_view: true, can_create: false, can_edit: false, can_delete: false }];
        setData('permissions', newPermissions);
    };

    const updatePermission = (moduleKey: string, action: keyof Omit<ModulePermission, 'module'>, value: boolean) => {
        const newPermissions = data.permissions.map((p) =>
            p.module === moduleKey ? { ...p, [action]: value } : p
        );
        setData('permissions', newPermissions);
    };

    const getPermission = (moduleKey: string) => {
        return data.permissions.find((p) => p.module === moduleKey);
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('users.store'));
    };

    const moduleLabels = t.users.modules as Record<string, string>;
    const roleLabels = t.users.roles as Record<string, string>;

    return (
        <AuthenticatedLayout header={<h1 className="text-xl font-semibold text-slate-900 dark:text-white">{t.users.form.newTitle}</h1>}>
            <Head title={t.users.form.newTitle} />

            <div className="mx-auto max-w-4xl">
                <form onSubmit={submit} className="space-y-6 rounded-2xl border border-gray-200 bg-white p-6 dark:border-white/10 dark:bg-white/5">
                    <div className="space-y-6">
                        <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.common.form.generalInfo}</h2>

                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <label htmlFor="name" className="block text-sm font-medium text-slate-700 dark:text-slate-200">
                                    {t.common.form.fullName}
                                </label>
                                <input
                                    type="text"
                                    id="name"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    className="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-300 focus:outline-none focus:ring-1 focus:ring-amber-300 dark:border-white/15 dark:bg-slate-900/70 dark:text-slate-200"
                                    autoFocus
                                />
                                <InputError message={errors.name} />
                            </div>

                            <div>
                                <label htmlFor="email" className="block text-sm font-medium text-slate-700 dark:text-slate-200">
                                    {t.common.form.emailRequired}
                                </label>
                                <input
                                    type="email"
                                    id="email"
                                    value={data.email}
                                    onChange={(e) => setData('email', e.target.value)}
                                    className="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-300 focus:outline-none focus:ring-1 focus:ring-amber-300 dark:border-white/15 dark:bg-slate-900/70 dark:text-slate-200"
                                />
                                <InputError message={errors.email} />
                            </div>
                        </div>

                        <p className="flex items-start gap-2 rounded-lg border border-amber-300/40 bg-amber-50 p-3 text-sm text-slate-700 dark:bg-amber-300/10 dark:text-slate-200">
                            <Mail className="mt-0.5 size-4 shrink-0 text-amber-500" />
                            {t.users.form.inviteHint}
                        </p>
                    </div>

                    <div className="space-y-6 border-t border-gray-200 dark:border-white/10 pt-6">
                        <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.common.form.assignment}</h2>

                        <div className="grid grid-cols-2 gap-4">
                            {/* Un co-gérant voit toutes les boutiques : pas de boutique à choisir. */}
                            {data.role !== 'admin' && (
                            <div>
                                <label htmlFor="shop_id" className={`block text-sm font-medium ${canPickShop ? 'text-slate-700 dark:text-slate-200' : 'text-slate-500 dark:text-slate-400'}`}>
                                    {t.common.misc.shop}
                                </label>
                                <select
                                    id="shop_id"
                                    value={data.shop_id}
                                    onChange={(e) => setData('shop_id', e.target.value)}
                                    disabled={!canPickShop}
                                    className={`mt-1 block w-full rounded-lg border px-3 py-2 focus:outline-none focus:ring-1 ${
                                        canPickShop
                                            ? 'border-white/15 bg-slate-900/70 text-slate-200 focus:border-amber-300 focus:ring-amber-300'
                                            : 'border-slate-600 bg-slate-800/50 text-slate-500 cursor-not-allowed'
                                    }`}
                                >
                                    <option value="">
                                        {t.common.form.selectShop}
                                    </option>
                                    {shops.map((shop) => (
                                        <option key={shop.id} value={shop.id}>{shopLabel(shop, shops)}</option>
                                    ))}
                                </select>
                                {!canPickShop && <p className="mt-1 text-xs text-slate-500">{t.common.form.shopAssignHint}</p>}
                                <InputError message={errors.shop_id} />
                            </div>
                            )}

                            <div>
                                <label htmlFor="role" className="block text-sm font-medium text-slate-700 dark:text-slate-200">
                                    {t.common.form.role}
                                </label>
                                <select
                                    id="role"
                                    value={data.role}
                                    onChange={(e) => changeRole(e.target.value)}
                                    className="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-slate-900 focus:border-amber-300 focus:outline-none focus:ring-1 focus:ring-amber-300 dark:border-white/15 dark:bg-slate-900/70 dark:text-slate-200"
                                >
                                    {ROLE_KEYS.filter((key) => assignableRoles.includes(key)).map((key) => (
                                        <option key={key} value={key}>{roleLabels[key] || key}</option>
                                    ))}
                                </select>
                                <InputError message={errors.role} />
                                {data.role === 'admin' && (
                                    <p className="mt-2 flex items-start gap-2 rounded-lg border border-amber-300/40 bg-amber-50 p-2.5 text-xs text-slate-700 dark:bg-amber-300/10 dark:text-slate-200">
                                        <Info className="mt-0.5 size-3.5 shrink-0 text-amber-500" />
                                        {t.users.form.adminRoleHint}
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                id="is_active"
                                checked={data.is_active}
                                onChange={(e) => setData('is_active', e.target.checked)}
                                className="size-4 rounded border-gray-300 bg-white text-amber-300 focus:ring-amber-300 focus:ring-offset-white dark:border-white/15 dark:bg-slate-900/70 dark:focus:ring-offset-slate-950"
                            />
                            <label htmlFor="is_active" className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                {t.common.form.activeUser}
                            </label>
                        </div>
                    </div>

                    {/* Un co-gérant a tous les modules : rien à cocher. */}
                    {data.role !== 'admin' && (
                    <div className="space-y-4 border-t border-white/10 pt-6">
                        <div className="flex items-center gap-2">
                            <Shield className="size-5 text-amber-300" />
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t.common.form.modulePermissions}</h2>
                        </div>

                        <div className="space-y-3">
                            {Object.keys(modules).map((key) => {
                                const isSelected = selectedModules.includes(key);
                                const permission = getPermission(key);

                                return (
                                    <div key={key} className="rounded-lg border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                            <button
                                                type="button"
                                                onClick={() => toggleModule(key)}
                                                className="flex items-center gap-3"
                                            >
                                                <div className={`flex size-5 items-center justify-center rounded border ${
                                                    isSelected ? 'border-amber-300 bg-amber-300' : 'border-white/15 bg-slate-900/70'
                                                }`}>
                                                    {isSelected && <Check className="size-3 text-slate-950" />}
                                                </div>
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{moduleLabels[key] || modules[key]}</span>
                                            </button>

                                            {isSelected && permission && (
                                                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                                                    {(['can_view', 'can_create', 'can_edit', 'can_delete'] as const).map((action) => (
                                                        <label key={action} className="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                                                            <input
                                                                type="checkbox"
                                                                checked={permission[action]}
                                                                onChange={(e) => updatePermission(key, action, e.target.checked)}
                                                                className="size-4 rounded border-gray-300 bg-white text-amber-300 focus:ring-amber-300 focus:ring-offset-white dark:border-white/15 dark:bg-slate-900/70 dark:focus:ring-offset-slate-950"
                                                            />
                                                            {t.users.permActions[action]}
                                                        </label>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                    )}

                    <div className="flex items-center justify-end gap-3 border-t border-gray-200 dark:border-white/10 pt-4">
                        <Link
                            href={route('users.index')}
                            className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-gray-100 dark:border-white/15 dark:text-slate-200 dark:hover:bg-white/5"
                        >
                            {t.common.form.cancel}
                        </Link>
                        <button
                            type="submit"
                            disabled={processing}
                            className="rounded-lg bg-amber-300 px-6 py-2 text-sm font-semibold text-slate-950 transition-colors hover:bg-amber-200 disabled:opacity-50"
                        >
                            {processing ? t.common.form.creating : t.common.form.createUser}
                        </button>
                    </div>
                </form>
            </div>
        </AuthenticatedLayout>
    );
}
