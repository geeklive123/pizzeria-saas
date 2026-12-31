<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Test-only responses. Never register this adapter in the application container. */
final class SimulatedOnlineBank
{
    public int $generations = 0;

    public int $cancellations = 0;

    public bool $timeout = false;

    public bool $authFail = false;

    public bool $statusFail = false;

    public bool $cancelFail = false;

    public bool $cancelUnconfirmed = false;

    public bool $invalidImage = false;

    public bool $paidQr = false;

    public bool $bankCancelled = false;

    public bool $conflictingStatus = false;

    public string $paidBankId = 'bank-fake-1';

    public ?string $transactionId = 'simulated-transaction';

    public string $paymentAmount = '24.00';

    public $onGenerate = null;

    public function install(): void
    {
        if (! app()->runningUnitTests() || ! app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('El banco simulado exige pruebas y SQLite en memoria.');
        }

        Http::allowStrayRequests([]);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'authentication/encrypt')) {
                return Http::response('"encrypted"');
            }
            if (str_contains($request->url(), 'authentication/authenticate')) {
                return $this->authFail ? Http::response(['responseCode' => 5], 401) : Http::response(['responseCode' => 0, 'token' => 'fake-token']);
            }
            if (str_contains($request->url(), 'generateQR')) {
                $this->generations++;
                if ($this->onGenerate) {
                    ($this->onGenerate)();
                }
                if ($this->timeout) {
                    return Http::failedConnection();
                }

                return Http::response(['responseCode' => 0, 'qrId' => 'bank-fake-'.$this->generations, 'qrImage' => $this->invalidImage ? 'invalid-image' : 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=']);
            }
            if (str_contains($request->url(), 'cancelQR')) {
                $this->cancellations++;
                if ($this->cancelFail) {
                    return Http::failedConnection();
                }
                if (! $this->cancelUnconfirmed && ! $this->paidQr) {
                    $this->bankCancelled = true;
                }

                return Http::response(['responseCode' => 0, 'message' => '']);
            }
            if (str_contains($request->url(), 'statusQR')) {
                if ($this->statusFail) {
                    return Http::failedConnection();
                }

                if ($this->conflictingStatus) {
                    return Http::response(['responseCode' => 0, 'statusQrCode' => 1, 'statusQRCode' => 9]);
                }

                return Http::response(['responseCode' => 0, 'statusQrCode' => $this->bankCancelled ? 9 : ($this->paidQr ? 1 : 0),
                    'payment' => ['qrId' => $this->paidBankId, 'amount' => $this->paymentAmount, 'currency' => 'BOB', 'transactionId' => $this->transactionId]]);
            }
            throw new RuntimeException('Unexpected simulated bank request.');
        });
    }
}
