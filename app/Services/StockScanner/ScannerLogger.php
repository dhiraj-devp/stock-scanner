<?php

namespace App\Services\StockScanner;

use App\Models\ScannerExecutionLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ScannerLogger
{
    protected ?int $currentScanId = null;
    protected string $currentStage = 'INITIALIZATION';

    protected const SENSITIVE_KEYS = [
        'authorization',
        'bearer',
        'api_key',
        'apikey',
        'api_secret',
        'apisecret',
        'totp_secret',
        'totpsecret',
        'access_token',
        'token',
        'password',
        'secret',
        'key',
    ];

    public function setScanId(?int $scanId): self
    {
        $this->currentScanId = $scanId;
        return $this;
    }

    public function getScanId(): ?int
    {
        return $this->currentScanId;
    }

    public function setStage(string $stage): self
    {
        $this->currentStage = $stage;
        return $this;
    }

    public function getStage(): string
    {
        return $this->currentStage;
    }

    public function debug(string $category, string $message, array $context = []): ?ScannerExecutionLog
    {
        return $this->log('DEBUG', $category, $message, $context);
    }

    public function info(string $category, string $message, array $context = []): ?ScannerExecutionLog
    {
        return $this->log('INFO', $category, $message, $context);
    }

    public function warning(string $category, string $message, array $context = []): ?ScannerExecutionLog
    {
        return $this->log('WARNING', $category, $message, $context);
    }

    public function error(string $category, string $message, array $context = []): ?ScannerExecutionLog
    {
        return $this->log('ERROR', $category, $message, $context);
    }

    public function critical(string $category, string $message, array $context = []): ?ScannerExecutionLog
    {
        return $this->log('CRITICAL', $category, $message, $context);
    }

    public function logApiCall(
        string $endpoint,
        string $httpMethod,
        ?array $parameters,
        ?array $payload,
        ?int $responseStatus,
        mixed $rawResponse,
        int $durationMs,
        ?string $symbol = null,
        ?int $batchNumber = null,
        ?string $stage = null,
        ?string $message = null,
        ?array $summary = null
    ): ?ScannerExecutionLog {
        $stage = $stage ?? $this->currentStage;
        $redactedParams = $parameters ? $this->redactSensitiveData($parameters) : null;
        $redactedPayload = $payload ? $this->redactSensitiveData($payload) : null;
        $redactedSummary = $summary ? $this->redactSensitiveData($summary) : null;

        $responseString = null;
        if (is_string($rawResponse)) {
            $responseString = (string) $this->redactSensitiveData($rawResponse);
        } elseif (is_array($rawResponse) || is_object($rawResponse)) {
            $responseString = json_encode($this->redactSensitiveData((array) $rawResponse), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        // If response payload is greater than 64KB, store to disk and log file pointer
        if ($responseString !== null && strlen($responseString) > 65536) {
            $filename = 'scanner_payloads/scan_' . ($this->currentScanId ?? 'global') . '_' . time() . '_' . uniqid() . '.json';
            try {
                Storage::put($filename, $responseString);
                $preview = mb_substr($responseString, 0, 1000);
                $responseString = "[OFFLOADED_TO_STORAGE: {$filename}]\n\nPreview (first 1000 chars):\n" . $preview . "...";
            } catch (Throwable $e) {
                $responseString = mb_substr($responseString, 0, 65500) . "\n...[TRUNCATED]";
            }
        }

        $logLevel = ($responseStatus >= 200 && $responseStatus < 300) ? 'INFO' : ($responseStatus === 429 ? 'WARNING' : 'ERROR');
        $msg = (string) $this->redactSensitiveData(
            $message ?? sprintf('%s %s returned HTTP %s in %dms', $httpMethod, $endpoint, (string) $responseStatus, $durationMs)
        );

        return $this->createLogEntry([
            'scan_id' => $this->currentScanId,
            'execution_stage' => $stage,
            'log_level' => $logLevel,
            'log_category' => 'API_REQUEST',
            'message' => $msg,
            'endpoint' => $endpoint,
            'http_method' => strtoupper($httpMethod),
            'request_parameters' => $redactedParams,
            'request_payload' => $redactedPayload,
            'response_status' => $responseStatus,
            'response_payload' => $responseString,
            'processing_summary' => $redactedSummary,
            'duration_ms' => $durationMs,
            'symbol' => $symbol,
            'batch_number' => $batchNumber,
        ]);
    }

    public function log(string $level, string $category, string $message, array $context = []): ?ScannerExecutionLog
    {
        $stage = $context['stage'] ?? $this->currentStage;
        $scanId = $context['scan_id'] ?? $this->currentScanId;

        $exception = $context['exception'] ?? null;
        $exceptionClass = null;
        $exceptionMessage = null;
        $stackTrace = null;

        if ($exception instanceof Throwable) {
            $exceptionClass = get_class($exception);
            $exceptionMessage = (string) $this->redactSensitiveData($exception->getMessage());
            $stackTrace = (string) $this->redactSensitiveData($exception->getTraceAsString());
        }

        $symbol = $context['symbol'] ?? null;
        $batchNumber = $context['batch_number'] ?? null;
        $endpoint = $context['endpoint'] ?? null;
        $httpMethod = $context['http_method'] ?? null;
        $durationMs = $context['duration_ms'] ?? null;
        $responseStatus = $context['response_status'] ?? null;

        $requestParameters = isset($context['parameters']) ? $this->redactSensitiveData($context['parameters']) : null;
        $requestPayload = isset($context['payload']) ? $this->redactSensitiveData($context['payload']) : null;
        $processingSummary = isset($context['summary']) ? $this->redactSensitiveData($context['summary']) : null;

        $responsePayload = null;
        if (isset($context['response'])) {
            $resp = $context['response'];
            $responsePayload = is_string($resp)
                ? (string) $this->redactSensitiveData($resp)
                : json_encode($this->redactSensitiveData((array) $resp), JSON_PRETTY_PRINT);
        }

        return $this->createLogEntry([
            'scan_id' => $scanId,
            'execution_stage' => $stage,
            'log_level' => strtoupper($level),
            'log_category' => strtoupper($category),
            'message' => (string) $this->redactSensitiveData($message),
            'endpoint' => $endpoint,
            'http_method' => $httpMethod ? strtoupper($httpMethod) : null,
            'request_parameters' => $requestParameters,
            'request_payload' => $requestPayload,
            'response_status' => $responseStatus,
            'response_payload' => $responsePayload,
            'processing_summary' => $processingSummary,
            'duration_ms' => $durationMs,
            'symbol' => $symbol,
            'batch_number' => $batchNumber,
            'exception_class' => $exceptionClass,
            'exception_message' => $exceptionMessage,
            'stack_trace' => $stackTrace,
        ]);
    }

    protected function createLogEntry(array $data): ?ScannerExecutionLog
    {
        // 1. Mirror to standard Laravel application logger
        $level = strtolower($data['log_level']);
        $logContext = [
            'scan_id' => $data['scan_id'],
            'stage' => $data['execution_stage'],
            'category' => $data['log_category'],
        ];
        if (!empty($data['symbol'])) {
            $logContext['symbol'] = $data['symbol'];
        }

        match ($level) {
            'debug' => Log::debug($data['message'], $logContext),
            'warning' => Log::warning($data['message'], $logContext),
            'error' => Log::error($data['message'], $logContext),
            'critical' => Log::critical($data['message'], $logContext),
            default => Log::info($data['message'], $logContext),
        };

        // 2. Persist to scanner_execution_logs table
        try {
            return ScannerExecutionLog::create($data);
        } catch (Throwable $e) {
            Log::error('Failed to write to scanner_execution_logs: ' . $e->getMessage(), ['data' => $data]);
            return null;
        }
    }

    /**
     * Recursively redacts sensitive keys from arrays, strings, and query params.
     */
    public function redactSensitiveData(mixed $data): mixed
    {
        if (is_null($data) || is_bool($data) || is_int($data) || is_float($data)) {
            return $data;
        }

        if (is_string($data)) {
            // Check for Bearer tokens, Authorization headers, sensitive JSON fields, or query params
            $redacted = preg_replace('/Bearer\s+[A-Za-z0-9_\-\.\/\+\=]+/i', 'Bearer [REDACTED_TOKEN]', $data);
            $redacted = preg_replace(
                '/("?(?:authorization|api_key|apikey|api_secret|apisecret|totp_secret|totpsecret|access_token|password|secret)"?\s*:\s*")([^"]*)(")/i',
                '$1[REDACTED]$3',
                $redacted
            );
            $redacted = preg_replace(
                '/\b(access_token|api_key|api_secret|totp_secret|password)=([^\s&]+)/i',
                '$1=[REDACTED]',
                $redacted
            );
            return $redacted;
        }

        if (is_array($data)) {
            $sanitized = [];
            foreach ($data as $key => $value) {
                $lowerKey = strtolower((string) $key);
                $isSensitive = false;
                foreach (self::SENSITIVE_KEYS as $sensitiveKey) {
                    if (str_contains($lowerKey, $sensitiveKey)) {
                        $isSensitive = true;
                        break;
                    }
                }

                if ($isSensitive) {
                    $sanitized[$key] = '[REDACTED]';
                } else {
                    $sanitized[$key] = $this->redactSensitiveData($value);
                }
            }
            return $sanitized;
        }

        if (is_object($data)) {
            return $this->redactSensitiveData((array) $data);
        }

        return $data;
    }
}
