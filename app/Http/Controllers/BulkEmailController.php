<?php

namespace App\Http\Controllers;

use App\Mail\SendBulkEmailToClients;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Admin > Send Email to Clients.
 *
 * Emails are sent directly, NOT queued (live has no queue worker). The page posts a few clients
 * at a time and shows the real result for each one.
 */
class BulkEmailController extends Controller
{
    /** Clients per request: small, so a request never reaches the server's time limit. */
    private const BATCH_SIZE = 5;

    public function create()
    {
        $clients = $this->eligibleClients()->orderBy('FirstName')->orderBy('LastName')->get()
            ->map(fn (User $user) => [
                'id' => (int) $user->UserID,
                'name' => trim($user->FirstName . ' ' . $user->LastName),
                'email' => trim($user->Email),
                'group' => $this->groupOf($user),
            ])->values();

        return view('admin.bulk-email.create', [
            'clients' => $clients,
            'batchSize' => self::BATCH_SIZE,
            // These mailers never deliver anything, so "accepted" would be misleading.
            'mailDisabled' => in_array(config('mail.default'), ['log', 'array'], true),
        ]);
    }

    /** Sends one small batch and returns the result for each client (JSON). */
    public function send(Request $request)
    {
        $data = $request->validate([
            'send_id' => 'required|uuid',
            'clients' => 'required|array|min:1|max:' . self::BATCH_SIZE,
            'clients.*' => 'required|integer|distinct',
            'subject' => 'required|string|max:255',
            'body' => 'required|string',
        ]);

        // Checked again here: a client may have been marked as fraud after the page was opened.
        $users = $this->eligibleClients()->whereIn('UserID', $data['clients'])->get()->keyBy('UserID');

        $results = [];
        foreach ($data['clients'] as $id) {
            [$status, $message] = $this->sendTo($users->get((int) $id), $data);
            $results[] = ['id' => (int) $id, 'status' => $status, 'message' => $message];
        }

        return response()->json(['results' => $results]);
    }

    /** Active clients with an email address. Never Inactive, never marked as fraud. */
    private function eligibleClients(): Builder
    {
        return User::query()
            ->where('Status', User::STATUS_ACTIVE)
            ->where(function ($query) {
                $query->whereNull('reason')->orWhereRaw('LOWER(reason) <> ?', ['fraud']);
            })
            ->whereNotNull('Email')
            ->where('Email', '<>', '');
    }

    private function groupOf(User $user): string
    {
        if ($user->isPendingApproval()) {
            return 'pending';
        }
        if ($user->isOnTrialPackage()) {
            return 'trial';
        }

        return empty($user->CurrentPackageID) ? 'no_plan' : 'paid';
    }

    /**
     * send_id identifies one click on Send. It is remembered per email address for a day, so
     * retrying after a lost connection never emails the same address twice.
     *
     * @return array{0: string, 1: string} status (sent|failed|skipped|unknown) and message
     */
    private function sendTo(?User $user, array $data): array
    {
        if (!$user) {
            return ['skipped', 'Inactive, marked as fraud, or has no email address.'];
        }

        $email = trim($user->Email);
        $key = 'bulk-email:' . $data['send_id'] . ':' . sha1(strtolower($email));

        if (!Cache::add($key, 'sending:' . $user->UserID, now()->addDay())) {
            [$state, $ownerId] = explode(':', (string) Cache::get($key, 'sending:' . $user->UserID));
            if ((int) $ownerId !== (int) $user->UserID) {
                return ['skipped', 'Same email address as another client in this list.'];
            }

            return $state === 'sent' ? $this->accepted() : $this->notSure();
        }

        try {
            Mail::to($email)->send(new SendBulkEmailToClients($data['subject'], (object) [
                'head' => '',
                'content' => 'Hello ' . trim($user->FirstName . ' ' . $user->LastName) . ',',
                'body1' => $data['body'],
                'body2' => '',
            ]));
        } catch (\Throwable $e) {
            Log::error('Client email failed', ['user_id' => $user->UserID, 'error' => $e->getMessage()]);

            // No answer from the mail service: it may have been sent, so never retry automatically.
            if (str_contains($e->getMessage(), 'Could not reach')) {
                return $this->notSure();
            }

            Cache::forget($key); // definitely not sent, so a retry is safe

            return ['failed', str_contains(strtolower($e->getMessage()), 'inactive')
                ? 'Blocked by Postmark because of an earlier bounce or spam complaint.'
                : 'The email could not be sent.'];
        }

        // If this write fails the state stays "sending", which also blocks a second email.
        rescue(fn () => Cache::put($key, 'sent:' . $user->UserID, now()->addDay()));

        return $this->accepted();
    }

    private function accepted(): array
    {
        return ['sent', 'Accepted for sending.'];
    }

    private function notSure(): array
    {
        return ['unknown', 'May have been sent. Check Postmark Activity before sending again.'];
    }
}
