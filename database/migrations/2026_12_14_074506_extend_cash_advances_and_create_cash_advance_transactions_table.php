<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cash_advances', function (Blueprint $table): void {
            $table->string('reference_number', 80)->nullable()->unique();
            $table->decimal('requested_amount', 14, 2)->nullable();
            $table->decimal('approved_amount', 14, 2)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('request_date')->nullable();
            $table->string('repayment_method', 30)->default('payroll');
            $table->decimal('deduction_per_payday', 14, 2)->nullable();
            $table->date('deduction_start_date')->nullable();
            $table->string('supporting_document_path', 512)->nullable();
            $table->text('remarks')->nullable();
            $table->text('approval_remarks')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->index(['status', 'request_date']);
        });

        Schema::table('cash_advance_repayments', function (Blueprint $table): void {
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
        });

        Schema::table('payroll', function (Blueprint $table): void {
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
        });

        Schema::create('cash_advance_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cash_advance_id')->constrained()->restrictOnDelete();
            $table->string('transaction_number', 100)->unique();
            $table->string('transaction_type', 40);
            $table->decimal('amount', 14, 2);
            $table->decimal('balance_after', 14, 2);
            $table->foreignId('payroll_id')->nullable()->constrained('payroll')->restrictOnDelete();
            $table->foreignId('cash_advance_repayment_id')->nullable()
                ->index()
                ->constrained('cash_advance_repayments')
                ->restrictOnDelete();
            $table->string('reference_number', 120)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('request_key', 120)->nullable()->unique();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->index(['cash_advance_id', 'recorded_at', 'id']);
            $table->index(['transaction_type', 'recorded_at']);
        });

        DB::table('cash_advances')->orderBy('id')->chunkById(100, function ($advances): void {
            foreach ($advances as $advance) {
                $legacyWasReleased = in_array($advance->status, ['approved', 'settled'], true);
                $amount = (float) $advance->amount;
                $balance = $advance->status === 'settled'
                    ? 0
                    : min($amount, max(0, (float) $advance->balance));
                $status = match ($advance->status) {
                    'settled' => 'fully_paid',
                    'approved' => $balance <= 0
                        ? 'fully_paid'
                        : ($balance < $amount ? 'partially_paid' : 'released'),
                    default => $advance->status,
                };
                $releasedAt = $legacyWasReleased
                    ? ($advance->approved_at ?? $advance->created_at)
                    : null;

                DB::table('cash_advances')
                    ->where('id', $advance->id)
                    ->update([
                        'reference_number' => 'CA-LEGACY-'.$advance->id,
                        'requested_amount' => $advance->amount,
                        'approved_amount' => $legacyWasReleased ? $advance->amount : null,
                        'requested_at' => $advance->created_at,
                        'request_date' => substr((string) $advance->created_at, 0, 10),
                        'released_by' => $legacyWasReleased ? $advance->approved_by : null,
                        'released_at' => $releasedAt,
                        'status' => $status,
                    ]);

                if (! $legacyWasReleased) {
                    continue;
                }

                DB::table('cash_advance_transactions')->insert([
                    'cash_advance_id' => $advance->id,
                    'transaction_number' => 'CA-TXN-LEGACY-RELEASE-'.$advance->id,
                    'transaction_type' => 'release',
                    'amount' => $advance->amount,
                    'balance_after' => $advance->amount,
                    'recorded_by' => $advance->approved_by,
                    'request_key' => 'legacy:release:'.$advance->id,
                    'recorded_at' => $releasedAt,
                    'created_at' => $releasedAt,
                    'updated_at' => $releasedAt,
                ]);

                $remainingBalance = $amount;
                DB::table('cash_advance_repayments')
                    ->where('cash_advance_id', $advance->id)
                    ->orderBy('paid_at')
                    ->orderBy('id')
                    ->get()
                    ->each(function ($repayment) use (&$remainingBalance, $advance): void {
                        $remainingBalance = max(0, $remainingBalance - (float) $repayment->amount);

                        DB::table('cash_advance_transactions')->insert([
                            'cash_advance_id' => $advance->id,
                            'transaction_number' => 'CA-TXN-LEGACY-REPAYMENT-'.$repayment->id,
                            'transaction_type' => 'payroll_repayment',
                            'amount' => $repayment->amount,
                            'balance_after' => number_format($remainingBalance, 2, '.', ''),
                            'payroll_id' => $repayment->payroll_id,
                            'cash_advance_repayment_id' => $repayment->id,
                            'recorded_by' => $repayment->recorded_by,
                            'request_key' => 'legacy:repayment:'.$repayment->id,
                            'recorded_at' => $repayment->paid_at,
                            'created_at' => $repayment->created_at,
                            'updated_at' => $repayment->updated_at,
                        ]);
                    });
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new LogicException('Cash advance workflow and ledger data are retained to prevent destructive rollback.');
    }
};
