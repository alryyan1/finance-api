<?php

namespace App\Services;

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PettyCashTransaction;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PettyCashApprovalService
{
    public function __construct(
        private readonly FirestoreApprovalService $firestore,
        private readonly WhatsAppService $whatsapp,
    ) {}

    /**
     * Record the manager's approval for a pending petty cash expense. Purely an
     * informational stamp alongside the auditor's and finance manager's — it
     * does not post the journal entry (the finance manager's approval does
     * that) and does not gate it. Idempotent — re-approving an already
     * approved transaction is a no-op, so redelivered webhooks are safe.
     */
    public function approve(PettyCashTransaction $transaction, int $approverUserId): PettyCashTransaction
    {
        abort_if($transaction->type !== 'expense', 422, 'لا يخضع هذا النوع من الحركات للاعتماد.');

        $wasNewApproval = false;

        $transaction = DB::transaction(function () use ($transaction, $approverUserId, &$wasNewApproval) {
            $transaction = PettyCashTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($transaction->manager_approved_at !== null) {
                return $transaction->load(['contraAccount:id,code,name', 'party:id,name', 'costCenter:id,name', 'lines.contraAccount:id,code,name', 'creditLines.sourceAccount:id,code,name', 'managerApprovedBy:id,name']);
            }

            $transaction->update(['manager_approved_at' => now(), 'manager_approved_by_user_id' => $approverUserId]);
            $wasNewApproval = true;

            return $transaction->fresh(['contraAccount:id,code,name', 'party:id,name', 'costCenter:id,name', 'lines.contraAccount:id,code,name', 'creditLines.sourceAccount:id,code,name', 'managerApprovedBy:id,name']);
        });

        // Firestore is a best-effort mirror, not the source of truth — never let it
        // fail the approval itself (e.g. when Firebase credentials aren't configured).
        if ($wasNewApproval) {
            try {
                $this->firestore->markApproved($transaction->id);
            } catch (\Throwable $e) {
                Log::error('Failed to sync petty cash approval to Firestore', [
                    'transaction_id' => $transaction->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $transaction;
    }

    /**
     * Records the auditor's review of a pending petty cash expense. Purely an
     * informational stamp alongside the manager's — it does not post the journal
     * entry and does not gate the manager's approval. Idempotent, like approve().
     *
     * When petty_cash_require_manager_first is enabled, the manager (المدير
     * العام) must approve before the auditor is allowed to.
     */
    public function approveAuditor(PettyCashTransaction $transaction, int $approverUserId): PettyCashTransaction
    {
        abort_if($transaction->type !== 'expense', 422, 'لا يخضع هذا النوع من الحركات للتدقيق.');

        return DB::transaction(function () use ($transaction, $approverUserId) {
            $transaction = PettyCashTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            abort_if(
                $this->requiresManagerApprovalFirst() && $transaction->manager_approved_at === null,
                422,
                'لا يمكن تدقيق المصروف قبل اعتماد المدير العام.'
            );

            if ($transaction->auditor_approved_at === null) {
                $transaction->update(['auditor_approved_at' => now(), 'auditor_approved_by_user_id' => $approverUserId]);
            }

            return $transaction->fresh(['contraAccount:id,code,name', 'party:id,name', 'costCenter:id,name', 'lines.contraAccount:id,code,name', 'creditLines.sourceAccount:id,code,name', 'managerApprovedBy:id,name', 'auditorApprovedBy:id,name']);
        });
    }

    /**
     * Records the finance manager's approval for a pending petty cash expense
     * — this is what posts the journal entry (moved here from the manager's
     * approval). Idempotent — re-approving an already approved transaction is
     * a no-op, so redelivered webhooks are safe.
     *
     * When petty_cash_require_manager_first is enabled, the manager (المدير
     * العام) must approve before the finance manager is allowed to.
     */
    public function approveFinanceManager(PettyCashTransaction $transaction, int $approverUserId): PettyCashTransaction
    {
        abort_if($transaction->type !== 'expense', 422, 'لا يخضع هذا النوع من الحركات للاعتماد.');

        return DB::transaction(function () use ($transaction, $approverUserId) {
            $transaction = PettyCashTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            abort_if(
                $this->requiresManagerApprovalFirst() && $transaction->manager_approved_at === null,
                422,
                'لا يمكن اعتماد إذن الصرف قبل اعتماد المدير العام.'
            );

            if ($transaction->finance_manager_approved_at === null) {
                $transaction->update(['finance_manager_approved_at' => now(), 'finance_manager_approved_by_user_id' => $approverUserId]);
                $transaction->refresh();
                $this->postJournalEntry($transaction);
            }

            return $transaction->fresh(['contraAccount:id,code,name', 'party:id,name', 'costCenter:id,name', 'lines.contraAccount:id,code,name', 'creditLines.sourceAccount:id,code,name', 'managerApprovedBy:id,name', 'auditorApprovedBy:id,name', 'financeManagerApprovedBy:id,name']);
        });
    }

    /**
     * Whether the auditor's and finance manager's approvals require the
     * manager's (المدير العام) approval to come first. Configurable via
     * Settings so installs that rely on the three approvals being
     * independent keep working unchanged.
     */
    private function requiresManagerApprovalFirst(): bool
    {
        return filter_var(
            Setting::where('key', 'petty_cash_require_manager_first')->value('value'),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    /**
     * Sets or clears the auditor's free-text note on a transaction. Independent
     * of approveAuditor() — usable whether or not the transaction has been
     * audited yet, so the auditor can annotate a review after the fact.
     */
    public function updateAuditorComment(PettyCashTransaction $transaction, ?string $comment): PettyCashTransaction
    {
        $transaction->update(['auditor_comment' => $comment]);

        return $transaction->fresh(['contraAccount:id,code,name', 'party:id,name', 'costCenter:id,name', 'lines.contraAccount:id,code,name', 'creditLines.sourceAccount:id,code,name', 'managerApprovedBy:id,name', 'auditorApprovedBy:id,name']);
    }

    /**
     * Catches up MySQL with anything that happened via WhatsApp while nobody had
     * the app open: an approval tap (the now-removed real-time webhook used to
     * push these), or a receipt photo/PDF attached through the bot's list-picker
     * flow, which uploads straight to Firebase Storage and updates the Firestore
     * mirror doc directly. Called for each expense whenever the transactions list
     * loads — cheap, since it's a single Firestore read, and a no-op the instant
     * nothing on the mirror doc is new.
     *
     * Not gated on transaction status: a receipt attached via WhatsApp after the
     * manager already approved must still sync, so this keeps checking even
     * once status is "approved".
     */
    public function reconcileFromFirestore(PettyCashTransaction $transaction): PettyCashTransaction
    {

        $doc = $this->firestore->fetch($transaction->id);
        if (! $doc) {
            return $transaction;
        }

        if (($doc['manager_approved'] ?? false) && ! $transaction->manager_approved_at) {
            $managerId = (int) Setting::where('key', 'petty_cash_manager_user_id')->value('value');
            if ($managerId) {
                $transaction = $this->approve($transaction, $managerId);
            }
        }

        $documentUrl = $doc['document_url'] ?? null;
        if ($documentUrl && $documentUrl !== $transaction->document_firebase_url) {
            $transaction = $this->syncDocumentFromFirestore($transaction, $documentUrl, $doc['document_type'] ?? null);
        }

        return $transaction;
    }

    /**
     * Pulls a receipt attached via the WhatsApp bot (uploaded straight to Firebase
     * Storage, never touching Laravel) down into local storage, so it behaves
     * exactly like one uploaded through the app — downloadable, viewable, and
     * replaceable from the Petty Cash page. Best-effort: a failure here (e.g. the
     * download URL has expired) leaves the transaction's existing document alone.
     */
    private function syncDocumentFromFirestore(PettyCashTransaction $transaction, string $documentUrl, ?string $documentType): PettyCashTransaction
    {
        try {
            $response = Http::get($documentUrl);
            if (! $response->successful()) {
                return $transaction;
            }

            if ($transaction->document_path) {
                Storage::disk('local')->delete($transaction->document_path);
            }

            $ext = $documentType === 'image' ? 'jpg' : 'pdf';
            $path = 'petty-cash-receipts/'.$transaction->id.'-whatsapp-'.Str::random(8).'.'.$ext;
            Storage::disk('local')->put($path, $response->body());

            $transaction->update([
                'document_path' => $path,
                'document_original_name' => $documentType === 'image' ? 'واتساب.jpg' : 'واتساب.pdf',
                'document_firebase_url' => $documentUrl,
            ]);

            return $transaction->fresh();
        } catch (\Throwable $e) {
            Log::error('Failed to sync WhatsApp-attached petty cash receipt from Firestore', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);

            return $transaction;
        }
    }

    /**
     * Imports "new expense" requests submitted through the WhatsApp Flow
     * (petty_cash_new_expense_request, triggered by texting "إذن جديد") as
     * real, pending petty cash transactions — the same effect as submitting
     * the in-app "مصروف جديد" form, including the usual approval
     * notifications. Runs automatically whenever the transactions list loads.
     * Best-effort per request: one that fails validation is dropped (its
     * Firestore doc removed) and the submitter is told why over WhatsApp,
     * rather than blocking every subsequent list load retrying it forever.
     *
     * @return int number of pending requests found and processed
     */
    public function importPendingWhatsAppRequests(): int
    {
        $requests = $this->firestore->fetchPendingWhatsAppRequests();

        foreach ($requests as $request) {
            $this->importOneWhatsAppRequest($request);
        }

        return count($requests);
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function importOneWhatsAppRequest(array $request): void
    {
        $requestId = (string) ($request['id'] ?? '');
        $phone = (string) ($request['submitted_by_phone'] ?? '');

        try {
            $bankAccountId = (int) Setting::where('key', 'petty_cash_bank_account_id')->value('value');
            $cashAccountId = (int) Setting::where('key', 'petty_cash_cash_account_id')->value('value');
            $configuredAccountIds = array_filter([$bankAccountId, $cashAccountId]);

            $requestedCreditAccountId = (int) ($request['credit_account_id'] ?? 0);
            $sourceAccountId = in_array($requestedCreditAccountId, $configuredAccountIds, true)
                ? $requestedCreditAccountId
                : $bankAccountId;

            if (! $sourceAccountId) {
                throw new \RuntimeException('لم يتم إعداد حساب البنك لصندوق النثريات بعد.');
            }

            $amount = (float) ($request['amount'] ?? 0);
            if ($amount <= 0) {
                throw new \RuntimeException('المبلغ غير صالح.');
            }

            $contraAccount = Account::where('id', (int) ($request['contra_account_id'] ?? 0))
                ->where('type', 'expense')
                ->first();
            if (! $contraAccount) {
                throw new \RuntimeException('حساب المصروف غير صالح.');
            }

            $date = now()->toDateString();
            if (FiscalYear::isDateLocked($date)) {
                throw new \RuntimeException('الفترة المالية الحالية مغلقة.');
            }

            $transaction = PettyCashTransaction::create([
                'source_account_id' => $sourceAccountId,
                'type' => 'expense',
                'status' => 'pending',
                'date' => $date,
                'amount' => $amount,
                'beneficiary_name' => ($request['beneficiary_name'] ?? null) ?: null,
                'contra_account_id' => $contraAccount->id,
                'description' => ($request['description'] ?? null) ?: null,
                'journal_entry_id' => null,
            ]);

            $this->firestore->createMirror($transaction);
            $this->whatsapp->sendApprovalNotifications($transaction);

            if ($phone !== '') {
                $this->whatsapp->sendText($phone, "تم إنشاء طلب الصرف رقم #{$transaction->id} بمبلغ ".number_format($amount, 2).' بانتظار الاعتماد.');
            }
        } catch (\Throwable $e) {
            Log::error('Failed to import WhatsApp petty cash request', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);

            if ($phone !== '') {
                try {
                    $this->whatsapp->sendText($phone, 'تعذّر إنشاء طلب الصرف: '.$e->getMessage());
                } catch (\Throwable) {
                    // best-effort
                }
            }
        } finally {
            if ($requestId !== '') {
                try {
                    $this->firestore->deletePendingWhatsAppRequest($requestId);
                } catch (\Throwable $e) {
                    Log::error('Failed to delete imported WhatsApp petty cash request from Firestore', [
                        'request_id' => $requestId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * Posts the journal entry for a petty cash transaction. For an expense, the
     * contra account (e.g. an expense account) is debited and the source
     * account (cash/bank) is credited. For a receipt/replenishment it's the
     * opposite — the source account (cash/bank) is debited since it's
     * receiving money, and the contra account (where the money came from) is
     * credited. `source_account_id` always refers to the petty cash/bank
     * account either way, which is what the "filter by account" dropdown relies on.
     */
    public function postJournalEntry(PettyCashTransaction $transaction): void
    {
        $desc = $transaction->description ?? ($transaction->type === 'expense' ? 'مصروف نثرية' : 'إذن قبض نثرية');

        $entry = JournalEntry::create([
            'date' => $transaction->date,
            'description' => $desc,
            'is_posted' => true,
        ]);

        $transaction->loadMissing(['lines', 'creditLines']);

        $contraLines = $transaction->lines->isNotEmpty()
            ? $transaction->lines->map(fn ($line) => ['account_id' => $line->contra_account_id, 'party_id' => $transaction->party_id, 'amount' => $line->amount])->all()
            : [['account_id' => $transaction->contra_account_id, 'party_id' => $transaction->party_id, 'amount' => $transaction->amount]];

        $sourceLines = $transaction->creditLines->isNotEmpty()
            ? $transaction->creditLines->map(fn ($line) => ['account_id' => $line->source_account_id, 'party_id' => null, 'amount' => $line->amount])->all()
            : [['account_id' => $transaction->source_account_id, 'party_id' => null, 'amount' => $transaction->amount]];

        [$debitLines, $creditLines] = $transaction->type === 'expense'
            ? [$contraLines, $sourceLines]
            : [$sourceLines, $contraLines];

        $toEntryLine = fn (array $l, bool $isDebit) => [
            'account_id' => $l['account_id'],
            'party_id' => $l['party_id'],
            'cost_center_id' => $transaction->cost_center_id,
            'debit' => $isDebit ? $l['amount'] : 0,
            'credit' => $isDebit ? 0 : $l['amount'],
            'description' => $desc,
        ];

        $entry->lines()->createMany([
            ...array_map(fn ($l) => $toEntryLine($l, true), $debitLines),
            ...array_map(fn ($l) => $toEntryLine($l, false), $creditLines),
        ]);

        $transaction->update(['journal_entry_id' => $entry->id, 'status' => 'approved']);
    }
}
