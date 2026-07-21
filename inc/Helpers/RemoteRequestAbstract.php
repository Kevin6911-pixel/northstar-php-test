<?php

namespace CBSNorthStar\Helpers;

use CBSNorthStar\Logger\CBSLogger;

abstract class RemoteRequestAbstract
{
    protected $result;
    protected string $url = '';
    protected array $args = [];
    protected $body;
    const CONTENT_TYPE = 'application/json';

    protected bool $logErrorToUI = true;
    protected array $payload;

    /**
     * Bounded inline retry for transient transport failures on the submit step.
     * Defaults to a single attempt (no retry); the submit path opts in via
     * post($url, $data, true). A customer is waiting during checkout, so the
     * ceiling is intentionally low and the backoff short.
     */
    const SUBMIT_MAX_ATTEMPTS = 3;
    protected int $maxAttempts = 1;
    /** Milliseconds to wait before attempt 2, 3, ... */
    protected array $retryBackoffMs = [250, 750];

    abstract public static  function create();

    abstract protected function prepareGet(array $data);
    abstract protected function preparePost(array $data);
    abstract protected function prepareDelete(array $data);

    public function prepareRequest($method, $args): RemoteRequestAbstract
    {
        $this->args['headers'] = $args['headers'] ?? [];
        $this->args['method'] = $method;
        $this->args['timeout'] = $args['timeout'] ?? 45;

        if(in_array($method,['POST', 'PUT'])) {
            $this->args['body'] = $this->body;
        }

        $this->payload = $this->args;

        return $this;
    }

    public function get(string $url, array $data)
    {
        $this->url = $url;
        return $this->prepareGet($data)
            ->request($this->url, $this->args);
    }

    public function post($url, array $data, bool $retryTransient = false)
    {
        $this->url = $url;
        $this->maxAttempts = $retryTransient ? self::SUBMIT_MAX_ATTEMPTS : 1;
        return $this->preparePost($data)
            ->request($this->url, $this->args, 'POST');
    }

    public function especialPost($url, $data)
    {
        $this->logErrorToUI = false;

        return $this->post($url, $data);
    }

    public function put($url,$data)
    {
        return $this->preparePost($data)
            ->request($url, $this->args, 'PUT');
    }

    public function especialPut($url, $data)
    {
        $this->logErrorToUI = false;
        return $this->put($url, $data);
    }

    public function delete($url, $data)
    {
        return $this->prepareDelete($data)
            ->request($url, $this->args, 'DELETE');
    }

    public function request($url, $args= [], $method = 'GET')
    {
        $this->url = $url;

        return $this->prepareRequest($method, $args)
            ->processRequest($this->payload, $this->logErrorToUI);
    }

    /**
     *
     * @param array $args
     * @param bool $logErrorToUI
     * @return mixed
     */
    abstract protected function processRequest(array $args, bool $logErrorToUI = true);

    protected function haveWordpressErrors($result): bool
    {
        if (is_wp_error($result)) {
            CBSLogger::api()->error('WordPress HTTP error', ['message' => $result->get_error_message()]);
            return true;
        }

        return false;
    }

    protected function responseFailed($result): bool
    {
        if($result['response']['code'] >= 300) {
            return true;
        }

        return false;
    }

    /**
     * Decide whether a failed wp_remote_request() result is worth retrying.
     *
     * Guiding rule: retry ONLY failures that prove the request never reached
     * the POS, so a retry can never create a duplicate check.
     *  - WP transport error that is NOT a timeout (connection refused, DNS,
     *    cURL connect failure): the connection was never established -> retry.
     *  - WP transport error that IS a timeout: ambiguous, the request may have
     *    reached the POS and only the response was lost -> do NOT retry.
     *  - Completed HTTP round-trip: retry only 503 (Service Unavailable: the
     *    POS explicitly did not process it). 500/502/504 are ambiguous for a
     *    submit, and 4xx / Ok=false are permanent -> do NOT retry.
     *
     * Deliberately conservative: double submission is worse than failure.
     * See CANDIDATE-README (Task 3) for the assumptions this rests on.
     */
    protected function isRetryableTransportFailure($result): bool
    {
        if (is_wp_error($result)) {
            $message = strtolower((string) $result->get_error_message());
            if (str_contains($message, 'timed out') || str_contains($message, 'timeout')) {
                return false;
            }
            return true;
        }

        return 503 === (int) wp_remote_retrieve_response_code($result);
    }

    /**
     * Run wp_remote_request() with bounded retry. Retries only while the result
     * is a retryable transient failure and attempts remain; otherwise returns
     * the last result unchanged. With $maxAttempts === 1 this is a single call.
     */
    protected function requestWithRetry(array $args)
    {
        $attempt = 0;
        do {
            $attempt++;
            $result = wp_remote_request($this->url, $args);

            $shouldRetry = $attempt < $this->maxAttempts
                && $this->isRetryableTransportFailure($result);

            if ($shouldRetry) {
                $backoffMs = $this->retryBackoffMs[$attempt - 1] ?? 0;
                CBSLogger::api()->info('Retrying WOAPI request after transient transport failure', [
                    'attempt'   => $attempt,
                    'url'       => $this->url,
                    'backoffMs' => $backoffMs,
                ]);
                usleep($backoffMs * 1000);
            }
        } while ($shouldRetry);

        return $result;
    }

    /**
     * @param $result
     * @return mixed
     */
    public function getResponse($result)
    {
        $body = wp_remote_retrieve_body($result);

        return json_decode($body);
    }

}
