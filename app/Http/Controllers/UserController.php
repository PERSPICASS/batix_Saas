<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\UserInvitation;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(): Response
    {
        $currentUser = auth()->user();

        $users = User::with('shop')
            ->where(function ($query) use ($currentUser) {
                // Propriétaire ou co-gérant : les utilisateurs de toutes les boutiques du compte
                if ($currentUser->isAccountAdmin()) {
                    $query->whereIn('shop_id', $currentUser->accessibleShopsQuery()->pluck('id'));
                } else {
                    // Pour les autres rôles, afficher uniquement les utilisateurs de la boutique active
                    $activeShopId = get_active_shop_id();
                    if ($activeShopId) {
                        $query->where('shop_id', $activeShopId);
                    } else {
                        // Si pas de boutique active, ne rien afficher
                        $query->whereRaw('1 = 0');
                    }
                }
            })
            ->orderBy('created_at', 'desc')
            ->paginate(15)
            ->through(fn (User $user) => $user->setAttribute('invitation_pending', $user->isInvitationPending()));

        return Inertia::render('Users/Index', [
            'users' => $users,
            'canCreateUser' => $currentUser->canCreateUser(),
            'remainingUsers' => $currentUser->remainingUserSlots(),
        ]);
    }

    public function create(): Response
    {
        $user = auth()->user();
        $shops = $user->accessibleShopsQuery()->select('id', 'name', 'city', 'slug', 'is_active')->orderBy('name')->get();

        return Inertia::render('Users/Create', [
            'shops' => $shops,
            'currentUserRole' => $user->role,
            // La liste qui valide le rôle à l'enregistrement : le menu affichait les six
            // rôles en dur, « Admin plateforme » compris, que le serveur refuse de toute façon.
            'assignableRoles' => self::assignableRoles($user),
            'roleDefaults' => self::roleDefaults($user),
            'modules' => UserPermission::MODULES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $currentUser = auth()->user();

        // Vérifier la limite d'utilisateurs
        if (!$currentUser->canCreateUser()) {
            $limits = $currentUser->getSubscriptionLimits();
            $max = $limits['max_users'];
            return back()->with('error', "Vous avez atteint la limite de {$max} utilisateur(s) de votre offre. Passez à un plan supérieur pour en ajouter davantage.");
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'shop_id' => self::shopIdRules($currentUser, $request->input('role')),
            'role' => ['required', Rule::in(self::assignableRoles($currentUser))],
            'is_active' => 'boolean',
            'permissions' => 'array',
            'permissions.*.module' => 'required|string',
            'permissions.*.can_view' => 'boolean',
            'permissions.*.can_create' => 'boolean',
            'permissions.*.can_edit' => 'boolean',
            'permissions.*.can_delete' => 'boolean',
        ]);

        $validated['shop_id'] = self::resolveShopId($currentUser, $validated);
        self::assertNotOrphan($validated['role'], $validated['shop_id']);

        // Une limite par boutique (essai avec dérogation) se vérifie sur la boutique choisie.
        if ($validated['shop_id'] && !$currentUser->canCreateUser((int) $validated['shop_id'])) {
            return back()->with('error', self::shopFullMessage($currentUser));
        }

        $permissions = $validated['permissions'] ?? [];
        unset($validated['permissions']);

        // Le propriétaire ne choisit pas le mot de passe : l'employé le fait lui-même depuis
        // son invitation. D'ici là, un aléa que personne ne connaît ferme le compte.
        $user = User::create($validated + [
            'password' => Hash::make(Str::random(64)),
            'locale' => $currentUser->getLocale(),
        ]);

        // Si l'admin n'a coché aucune permission dans le formulaire, on applique les
        // valeurs par défaut du rôle plutôt que de laisser l'utilisateur sans aucun
        // accès (hasPermission() refuse tout module sans ligne en base).
        if (empty($permissions)) {
            foreach (UserPermission::defaultsForRole($user->role) as $module => $actions) {
                UserPermission::create(['user_id' => $user->id, 'module' => $module] + $actions);
            }
        } else {
            foreach ($permissions as $permission) {
                UserPermission::create([
                    'user_id' => $user->id,
                    'module' => $permission['module'],
                    'can_view' => $permission['can_view'] ?? false,
                    'can_create' => $permission['can_create'] ?? false,
                    'can_edit' => $permission['can_edit'] ?? false,
                    'can_delete' => $permission['can_delete'] ?? false,
                ]);
            }
        }

        // Log activity
        ActivityLogger::created($user, "{$user->name} ({$user->email})");

        return $this->afterInvitation($user, $currentUser, "Utilisateur créé. Une invitation a été envoyée à {$user->email}.");
    }

    public function edit(string $code_user, User $user): Response
    {
        $currentUser = auth()->user();

        if (!$currentUser->accessibleShopsQuery()->where('id', $user->shop_id)->exists()
            || !self::canManage($currentUser, $user)) {
            abort(403);
        }

        $shops = $currentUser->accessibleShopsQuery()->select('id', 'name', 'city', 'slug', 'is_active')->orderBy('name')->get();
        $user->load('permissions');

        $user->setAttribute('invitation_pending', $user->isInvitationPending());

        return Inertia::render('Users/Edit', [
            'user' => $user,
            // Pas pour soi-même ni pour un propriétaire : eux passent par « mot de passe oublié ».
            'canSendLink' => $user->id !== $currentUser->id && $user->role !== 'super_admin',
            'shops' => $shops,
            'currentUserRole' => $currentUser->role,
            'assignableRoles' => self::assignableRoles($currentUser),
            'roleDefaults' => self::roleDefaults($currentUser),
            'modules' => UserPermission::MODULES,
        ]);
    }

    public function update(Request $request, string $code_user, User $user): RedirectResponse
    {
        $currentUser = auth()->user();

        if (!$currentUser->accessibleShopsQuery()->where('id', $user->shop_id)->exists()
            || !self::canManage($currentUser, $user)) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,' . $user->id,
            'shop_id' => self::shopIdRules($currentUser, $request->input('role')),
            'role' => ['required', Rule::in(self::assignableRoles($currentUser))],
            'is_active' => 'boolean',
            'permissions' => 'array',
            'permissions.*.module' => 'required|string',
            'permissions.*.can_view' => 'boolean',
            'permissions.*.can_create' => 'boolean',
            'permissions.*.can_edit' => 'boolean',
            'permissions.*.can_delete' => 'boolean',
        ]);

        // Un utilisateur ne peut jamais modifier son propre rôle (auto-élévation de privilèges).
        if ($user->id === $currentUser->id) {
            $validated['role'] = $user->role;
        }

        $validated['shop_id'] = self::resolveShopId($currentUser, $validated, $user);
        self::assertNotOrphan($validated['role'], $validated['shop_id']);

        // Déplacer quelqu'un vers une boutique déjà pleine contournerait la limite par boutique.
        if ($validated['shop_id'] && (int) $validated['shop_id'] !== (int) $user->shop_id
            && !$currentUser->canCreateUser((int) $validated['shop_id'])) {
            return back()->with('error', self::shopFullMessage($currentUser));
        }

        $permissions = $validated['permissions'] ?? [];
        unset($validated['permissions']);

        $previousRole = $user->role;
        $user->update($validated);

        // Delete existing permissions and recreate
        $user->permissions()->delete();

        // Un changement de rôle sans case cochée (le formulaire n'en montre aucune pour un
        // administrateur) prend les valeurs par défaut du nouveau rôle, comme à la création.
        if (empty($permissions) && $previousRole !== $user->role) {
            foreach (UserPermission::defaultsForRole($user->role) as $module => $actions) {
                UserPermission::create(['user_id' => $user->id, 'module' => $module] + $actions);
            }
        }

        foreach ($permissions as $permission) {
            UserPermission::create([
                'user_id' => $user->id,
                'module' => $permission['module'],
                'can_view' => $permission['can_view'] ?? false,
                'can_create' => $permission['can_create'] ?? false,
                'can_edit' => $permission['can_edit'] ?? false,
                'can_delete' => $permission['can_delete'] ?? false,
            ]);
        }

        // Log activity
        ActivityLogger::updated($user, [], "{$user->name} ({$user->email})");

        return redirect()->route('users.index', ['code_user' => request()->route('code_user')])->with('success', 'Utilisateur mis à jour avec succès.');
    }

    /** Renvoie le lien par email (invitation, ou nouveau mot de passe). */
    public function sendInvitation(string $code_user, User $user): RedirectResponse
    {
        $currentUser = auth()->user();
        $this->authorizeLink($currentUser, $user);

        $message = $user->isInvitationPending()
            ? "Invitation renvoyée à {$user->email}."
            : "Un lien pour choisir un nouveau mot de passe a été envoyé à {$user->email}.";

        return $this->afterInvitation($user, $currentUser, $message);
    }

    /**
     * Un nouveau lien, rendu au propriétaire pour qu'il le transmette lui-même (WhatsApp)
     * — sans email. Le lien précédent cesse de fonctionner.
     */
    public function invitationLink(string $code_user, User $user): RedirectResponse
    {
        $this->authorizeLink(auth()->user(), $user);

        return back()->with('invitationLink', [
            'url' => UserInvitation::issue($user),
            'name' => $user->name,
            'pending' => $user->isInvitationPending(),
        ]);
    }

    /**
     * Envoie le lien par email et le rend aussi à la page : si l'email n'arrive pas, le
     * propriétaire peut le transmettre autrement sans en émettre un autre.
     */
    private function afterInvitation(User $user, User $sentBy, string $success): RedirectResponse
    {
        try {
            $url = UserInvitation::send($user, $sentBy);
        } catch (\Throwable $e) {
            report($e);
            $url = UserInvitation::issue($user);
            $success = "L'email n'a pas pu être envoyé à {$user->email}. Transmettez-lui le lien ci-dessous.";
        }

        return redirect()->route('users.index', ['code_user' => request()->route('code_user')])
            ->with('success', $success)
            ->with('invitationLink', ['url' => $url, 'name' => $user->name, 'pending' => $user->isInvitationPending()]);
    }

    /** Un employé du compte, jamais soi-même ni le propriétaire : eux ont « mot de passe oublié ». */
    private function authorizeLink(User $currentUser, User $user): void
    {
        if ($user->id === $currentUser->id || $user->role === 'super_admin'
            || !self::canManage($currentUser, $user)
            || !$currentUser->accessibleShopsQuery()->where('id', $user->shop_id)->exists()) {
            abort(403);
        }
    }

    public function destroy(string $code_user, User $user): RedirectResponse
    {
        if ($user->id === auth()->id()) {
            return redirect()->route('users.index', ['code_user' => request()->route('code_user')])->with('error', 'Vous ne pouvez pas supprimer votre propre compte.');
        }

        if (!auth()->user()->accessibleShopsQuery()->where('id', $user->shop_id)->exists()
            || !self::canManage(auth()->user(), $user)) {
            abort(403);
        }

        $userName = $user->name;
        $userEmail = $user->email;
        
        $user->permissions()->delete();
        $user->delete();

        // Log activity
        ActivityLogger::deleted($user, "{$userName} ({$userEmail})");

        return redirect()->route('users.index', ['code_user' => request()->route('code_user')])->with('success', "L'utilisateur {$userName} a été supprimé avec succès.");
    }

    /**
     * Règles de validation de `shop_id` à la création/modification d'un utilisateur.
     *
     * La boutique est le SEUL lien entre un employé et son compte (`shop.user_id` →
     * propriétaire) : un employé sans boutique n'appartient à aucun compte. Il échappe
     * donc au quota (`canCreateUser()` compte via `whereHas('shop')`), n'apparaît dans
     * aucune liste, et ne peut plus être ni modifié ni supprimé — les gardes exigent
     * que sa boutique fasse partie de celles de l'appelant. Un tel compte est un
     * fantôme irrécupérable, d'où l'obligation.
     *
     * Aucun rôle n'y échappe : `super_admin` ne s'attribue plus ici (un tel invité devenait
     * un nouveau propriétaire sans boutique). Le co-gérant du compte, c'est `admin`.
     */
    private static function shopIdRules(User $currentUser, ?string $role): array
    {
        // Un manager ne choisit pas la boutique — l'UI désactive le champ et
        // resolveShopId() rattache l'utilisateur à la sienne. La valeur reçue est ignorée.
        if (!$currentUser->isAccountAdmin()) {
            return ['nullable'];
        }

        return [
            // Un co-gérant voit toutes les boutiques : le formulaire ne lui en demande pas,
            // resolveShopId() lui donne une boutique principale.
            $role === 'admin' ? 'nullable' : 'required',
            Rule::exists('shops', 'id')->whereIn('id', $currentUser->accessibleShopsQuery()->pluck('id')),
        ];
    }

    /**
     * Boutique effective d'un utilisateur créé/modifié. Le propriétaire et le co-gérant
     * choisissent explicitement ; pour tout autre appelant (un manager, dont le champ est désactivé
     * côté UI) l'utilisateur rejoint la boutique de l'appelant — sans quoi il serait
     * créé sans boutique, donc orphelin (cf. shopIdRules).
     */
    private static function resolveShopId(User $currentUser, array $validated, ?User $target = null): ?int
    {
        if (!$currentUser->isAccountAdmin()) {
            return $currentUser->shop_id;
        }

        if (!empty($validated['shop_id'])) {
            return (int) $validated['shop_id'];
        }

        // Co-gérant sans boutique choisie : il garde la sienne, sinon la première du compte.
        // Elle ne borne pas son accès, elle le rattache au compte (shop_id = seul lien).
        if ($validated['role'] === 'admin') {
            return $target?->shop_id ?? $currentUser->accessibleShopsQuery()->orderBy('shops.id')->value('shops.id');
        }

        return null;
    }

    /**
     * Dernier filet : la boutique est le seul lien d'un employé vers son compte, donc
     * l'écrire sans boutique le rendrait invisible, hors quota et non supprimable.
     * Attrape les chemins que shopIdRules() ne couvre pas — typiquement un appelant
     * lui-même sans boutique, dont resolveShopId() propagerait le null.
     */
    private static function assertNotOrphan(string $role, ?int $shopId): void
    {
        if ($shopId === null) {
            throw ValidationException::withMessages([
                'shop_id' => "Un utilisateur de ce rôle doit être rattaché à une boutique.",
            ]);
        }
    }

    /**
     * Rôles que $currentUser peut attribuer. Jamais `super_admin` : ce rôle EST le
     * propriétaire du compte (abonnement, boutiques possédées), il naît à l'inscription.
     * Seul le propriétaire nomme un co-gérant (`admin`).
     */
    private static function assignableRoles(User $currentUser): array
    {
        $all = ['admin', 'manager', 'stock_manager', 'billing_clerk', 'cashier', 'staff'];

        if (in_array($currentUser->role, ['super_admin', 'admin_platforme'])) {
            return $all;
        }

        return array_values(array_diff($all, ['admin']));
    }

    /**
     * Modules cochés d'office quand on choisit un rôle dans le formulaire : les mêmes
     * valeurs que celles appliquées quand rien n'est coché (UserPermission::defaultsForRole).
     */
    private static function roleDefaults(User $currentUser): array
    {
        $defaults = [];
        foreach (self::assignableRoles($currentUser) as $role) {
            $defaults[$role] = collect(UserPermission::defaultsForRole($role))
                ->map(fn (array $actions, string $module) => ['module' => $module] + $actions)
                ->values()
                ->all();
        }

        return $defaults;
    }

    /**
     * Un co-gérant gère le personnel, ni le propriétaire ni un autre co-gérant : ça reste
     * au propriétaire. Le propriétaire peut avoir un `shop_id` (comptes anciens) et donc
     * passer la garde des boutiques accessibles — d'où ce test sur le rôle de la cible.
     */
    private static function canManage(User $currentUser, User $target): bool
    {
        if ($currentUser->role !== 'admin' || $target->id === $currentUser->id) {
            return true;
        }

        return !in_array($target->role, ['super_admin', 'admin'], true);
    }

    private static function shopFullMessage(User $currentUser): string
    {
        $perShop = $currentUser->getSubscriptionLimits()['max_users_per_shop'] ?? null;

        return "Cette boutique a atteint sa limite de {$perShop} utilisateur(s). Choisissez une autre boutique ou passez à un plan supérieur.";
    }
}
