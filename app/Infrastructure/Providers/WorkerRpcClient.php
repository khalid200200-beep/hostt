<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

class WorkerRpcClient
{
    /**
     * Invoke deployment-worker/worker.php as a separate restricted child process using array argv (zero shell!) and HMAC-SHA256 signature.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function invoke(array $payload, float $timeoutSeconds = 320.0): array
    {
        $secret = (string) config('deploypilot.worker.shared_hmac_secret', 'worker_hmac_local_dev_placeholder');
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $envelope = json_encode([
            'payload_json' => $payloadJson,
            'signature' => hash_hmac('sha256', $payloadJson, $secret),
        ], JSON_THROW_ON_ERROR);

        $transport = (string) config('deploypilot.worker.transport', 'local_process');
        if ($transport === 'remote_mtls') {
            $endpoint = (string) config('deploypilot.worker.endpoint', '');
            if ($endpoint === '') {
                throw new RuntimeException('DEPLOYPILOT_WORKER_ENDPOINT is required when DEPLOYPILOT_WORKER_TRANSPORT=remote_mtls.');
            }

            $options = ['timeout' => $timeoutSeconds];
            $caPath = (string) config('deploypilot.worker.tls_ca_path', '');
            $certPath = (string) config('deploypilot.worker.tls_cert_path', '');
            $keyPath = (string) config('deploypilot.worker.tls_key_path', '');

            if ($caPath !== '') {
                $options['verify'] = $caPath;
            }
            if ($certPath !== '') {
                $options['cert'] = $certPath;
            }
            if ($keyPath !== '') {
                $options['ssl_key'] = $keyPath;
            }

            $response = \Illuminate\Support\Facades\Http::withOptions($options)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->withBody($envelope, 'application/json')
                ->post($endpoint);

            $decoded = $response->json();
            if (! $response->successful() || ! is_array($decoded) || empty($decoded['ok'])) {
                $msg = is_array($decoded) && isset($decoded['message'])
                    ? (string) $decoded['message']
                    : ('Remote worker request failed: HTTP '.$response->status());
                throw new RuntimeException(trim($msg));
            }

            return $decoded;
        }

        $workerScript = base_path('deployment-worker/worker.php');
        $process = new Process(
            [PHP_BINARY, $workerScript],
            base_path(),
            [
                'DEPLOYPILOT_WORKER_HMAC_SECRET' => $secret,
                'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
                'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
            ],
            $envelope,
            $timeoutSeconds
        );

        $process->run();
        $stdout = trim($process->getOutput());
        $decoded = $stdout !== '' ? json_decode($stdout, true) : null;

        if (! $process->isSuccessful() || ! is_array($decoded) || empty($decoded['ok'])) {
            $msg = is_array($decoded) && isset($decoded['message'])
                ? (string) $decoded['message']
                : ('Worker process failed: '.$process->getErrorOutput().' '.$stdout);
            throw new RuntimeException(trim($msg));
        }

        return $decoded;
    }

    public function materializeArtifactPath(string $diskName, string $key): string
    {
        if ($diskName === 'local') {
            return Storage::disk('local')->path($key);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dp_wrk_art_');
        file_put_contents((string) $tmp, Storage::disk($diskName)->get($key));

        return (string) $tmp;
    }
}
