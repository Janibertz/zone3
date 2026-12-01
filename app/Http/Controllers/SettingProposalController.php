<?php

namespace App\Http\Controllers;

use App\Models\SettingProposal;
use App\Services\Coach\SettingProposals;
use Illuminate\Http\Request;

/**
 * Annehmen oder Ablehnen eines Einstellungsvorschlags (Stufe 4) auf Heute.
 * Telegram ruft dieselben Methoden in {@see SettingProposals} auf.
 */
class SettingProposalController extends Controller
{
    public function accept(Request $request, SettingProposal $proposal, SettingProposals $proposals)
    {
        abort_unless($proposal->user_id === $request->user()->id, 404);

        return $proposals->accept($proposal)
            ? back()->with('success', 'Angenommen — gilt ab Montag, ' . $proposal->fresh()->applies_from->format('d.m.') . '.')
            : back();
    }

    public function reject(Request $request, SettingProposal $proposal, SettingProposals $proposals)
    {
        abort_unless($proposal->user_id === $request->user()->id, 404);
        $proposals->reject($proposal);

        return back()->with('success', 'Alles bleibt, wie es ist.');
    }
}
