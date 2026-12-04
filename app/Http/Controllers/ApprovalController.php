<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\ManagerApproval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * La validation par le gérant, vue de la caisse : le gérant tape son code PIN, la caisse
 * reçoit un jeton à usage unique pour l'action demandée. Voir ManagerApproval.
 */
class ApprovalController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pin' => 'required|string|regex:/^\d{4,6}$/',
            'action' => ['required', Rule::in(ManagerApproval::ACTIONS)],
            'shop_id' => 'required|integer',
            // Ce que le gérant a validé, pour le journal : « ligne Ciment 50 kg », « 15 000 ».
            'context' => 'nullable|string|max:120',
        ]);

        $user = Auth::user();
        abort_unless($user->accessibleShopsQuery()->whereKey($validated['shop_id'])->exists(), 403);

        ['token' => $token, 'approver' => $approver] = ManagerApproval::grant(
            $user, (int) $validated['shop_id'], $validated['action'], $validated['pin']
        );

        ActivityLogger::message('update', 'manager_approval', [
            'manager' => $approver->name,
            'cashier' => $user->name,
            'action' => __("activity.approval_actions.{$validated['action']}"),
            'context' => $validated['context'] ?? '',
        ]);

        return response()->json(['token' => $token, 'approver' => $approver->name]);
    }

    /** Le gérant ou l'administrateur choisit son code, en confirmant son mot de passe. */
    public function updatePin(Request $request): RedirectResponse
    {
        $user = Auth::user();
        abort_if(ManagerApproval::needed($user), 403);

        $validated = $request->validate([
            'current_password' => 'required|current_password',
            'pin' => 'nullable|string|regex:/^\d{4,6}$/|confirmed',
        ]);

        ManagerApproval::setPin($user, $validated['pin'] ?? null);

        return back()->with('success', empty($validated['pin']) ? 'Code PIN supprimé.' : 'Code PIN enregistré.');
    }
}
