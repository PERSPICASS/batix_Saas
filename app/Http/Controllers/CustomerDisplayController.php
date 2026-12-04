<?php

namespace App\Http\Controllers;

use App\Models\RegisterSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * L'écran client : un deuxième écran ou une tablette tournés vers le client, qui
 * affichent le ticket en cours, le total et la monnaie.
 *
 * Pas de websockets : la caisse pousse son état au serveur à chaque changement, l'écran
 * le relit toutes les secondes et demie. Le lien passe par un code court lié à la
 * session de caisse : il ne vaut plus rien à la clôture, et un nouveau code peut le
 * remplacer à tout moment. L'écran ne montre jamais le nom du client.
 */
class CustomerDisplayController extends Controller
{
    /** Pas de 0/O, 1/I/L : le code se tape sur une tablette, lu de loin. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const STATE_TTL = 43200;

    /** Le code de l'écran client de cette session ; `rotate` en crée un nouveau. */
    public function code(Request $request, string $code_user, RegisterSession $session): JsonResponse
    {
        $this->ensureOwn($session);

        if ($request->boolean('rotate') || !$session->display_code) {
            do {
                $code = '';
                for ($i = 0; $i < 6; $i++) {
                    $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
                }
            } while (RegisterSession::withoutGlobalScopes()->where('display_code', $code)->exists());

            $session->forceFill(['display_code' => $code])->save();
        }

        return response()->json([
            'code' => $session->display_code,
            'url' => route('customer-display.show', ['code' => $session->display_code], false),
        ]);
    }

    /** La caisse pousse ce que voit le client. */
    public function push(Request $request, string $code_user, RegisterSession $session): JsonResponse
    {
        $this->ensureOwn($session);

        $validated = $request->validate([
            'status' => 'required|in:idle,cart,paid',
            'lines' => 'array|max:200',
            'lines.*.name' => 'required|string|max:200',
            'lines.*.quantity' => 'required|numeric',
            'lines.*.unit' => 'nullable|string|max:20',
            'lines.*.unit_price' => 'required|numeric',
            'lines.*.list_price' => 'nullable|numeric',
            'lines.*.total' => 'required|numeric',
            'subtotal' => 'nullable|numeric',
            'discount' => 'nullable|numeric',
            'total' => 'required|numeric',
            'paid' => 'nullable|numeric',
            'change' => 'nullable|numeric',
            'points_earned' => 'nullable|integer',
        ]);

        Cache::put($this->stateKey($session->id), [...$validated, 'at' => now()->toIso8601String()], self::STATE_TTL);

        return response()->json(['ok' => true]);
    }

    /** La page publique : saisie du code, puis l'écran lui-même. */
    public function show(?string $code = null): Response
    {
        return Inertia::render('CustomerDisplay', ['code' => $code ? Str::upper($code) : null]);
    }

    /** Ce que l'écran affiche, relu toutes les secondes et demie. */
    public function state(string $code): JsonResponse
    {
        $session = RegisterSession::withoutGlobalScopes()
            ->with(['register:id,name', 'shop:id,name,currency'])
            ->where('display_code', Str::upper($code))
            ->whereNull('closed_at')
            ->first();

        if (!$session) {
            return response()->json(['error' => 'not_found'], 404);
        }

        return response()->json([
            'shop' => $session->shop?->name,
            'currency' => $session->shop?->currency,
            'register' => $session->register?->name,
            'state' => Cache::get($this->stateKey($session->id)) ?? ['status' => 'idle', 'lines' => [], 'total' => 0],
        ]);
    }

    private function ensureOwn(RegisterSession $session): void
    {
        abort_unless($session->isOpen() && $session->opened_by === Auth::id(), 403);
    }

    private function stateKey(int $sessionId): string
    {
        return "customer-display:{$sessionId}";
    }
}
