<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * La validation par le gérant : un caissier demande, le gérant tape son code PIN sur
 * la caisse, l'action passe.
 *
 * Le PIN ne voyage qu'une fois : l'échange rend un jeton à usage unique, valable
 * quelques minutes, lié à l'action, au caissier et à la boutique. C'est ce jeton que la
 * vente, le retour ou la sortie de caisse présentent ensuite. Un jeton obtenu pour une
 * sortie de caisse n'autorise donc pas une remise, ni un autre caissier.
 */
class ManagerApproval
{
    public const ACTIONS = ['discount', 'return', 'cash_out', 'remove_line', 'close_difference'];

    private const TTL_SECONDS = 300;

    /** Un gérant ou un administrateur du compte n'a pas à se faire valider. */
    public static function needed(User $user): bool
    {
        return !$user->isAccountAdmin() && $user->role !== 'manager';
    }

    /** Un PIN de 4 à 6 chiffres, stocké haché comme un mot de passe. */
    public static function setPin(User $user, ?string $pin): void
    {
        $user->forceFill(['approval_pin' => $pin === null || $pin === '' ? null : Hash::make($pin)])->save();
    }

    /**
     * Cherche, parmi les gérants et administrateurs du compte qui ont accès à cette
     * boutique, celui dont le PIN correspond, et rend un jeton pour cette action.
     *
     * @return array{token: string, approver: User}
     */
    public static function grant(User $cashier, int $shopId, string $action, string $pin): array
    {
        $ownerId = $cashier->ownerId();
        $approver = null;

        if ($ownerId !== null) {
            $candidates = User::query()
                ->whereNotNull('approval_pin')
                ->whereIn('role', ['super_admin', 'admin', 'manager'])
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->where(fn ($q) => $q->where('id', $ownerId)
                    ->orWhereHas('shop', fn ($s) => $s->where('user_id', $ownerId)))
                ->get();

            foreach ($candidates as $candidate) {
                if (Hash::check($pin, $candidate->approval_pin)
                    && $candidate->accessibleShopsQuery()->whereKey($shopId)->exists()) {
                    $approver = $candidate;
                    break;
                }
            }
        }

        if (!$approver) {
            throw ValidationException::withMessages(['pin' => 'Code PIN incorrect.']);
        }

        $token = Str::random(40);
        Cache::put(self::key($token), [
            'action' => $action,
            'cashier_id' => $cashier->id,
            'shop_id' => $shopId,
            'approver_id' => $approver->id,
        ], self::TTL_SECONDS);

        return ['token' => $token, 'approver' => $approver];
    }

    /**
     * Consomme le jeton : l'identifiant du gérant qui a validé, ou null si le jeton
     * manque, a expiré, a déjà servi, ou a été délivré pour autre chose.
     */
    public static function consume(?string $token, User $cashier, int $shopId, string $action): ?int
    {
        if (!$token) {
            return null;
        }

        // Retiré au premier usage, qu'il convienne ou non : un jeton ne se rejoue pas.
        $grant = Cache::pull(self::key($token));

        if (!is_array($grant)
            || $grant['action'] !== $action
            || (int) $grant['cashier_id'] !== $cashier->id
            || (int) $grant['shop_id'] !== $shopId) {
            return null;
        }

        return (int) $grant['approver_id'];
    }

    /**
     * L'action d'un caissier qui exige la validation du gérant : l'identifiant du gérant,
     * null si l'utilisateur n'en a pas besoin. Refuse sans jeton valable.
     */
    public static function require(User $user, ?string $token, int $shopId, string $action, string $field = 'approval'): ?int
    {
        if (!self::needed($user)) {
            return null;
        }

        $approverId = self::consume($token, $user, $shopId, $action);
        if ($approverId === null) {
            throw ValidationException::withMessages([$field => 'Cette action doit être validée par un gérant.']);
        }

        return $approverId;
    }

    private static function key(string $token): string
    {
        return 'manager-approval:' . hash('sha256', $token);
    }
}
