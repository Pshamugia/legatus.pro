<?php

namespace App\Services;

use App\Models\GmailAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Server-selected tools only. Mail content never controls recipients or tool names. */
class GmailClient
{
    public function token(GmailAccount $account): string
    {
        return Cache::lock('gmail-token:'.$account->id, 30)->block(3, function () use ($account): string {
            $account->refresh();
            $credentials = $account->credentials;
            if (($credentials['expires_at'] ?? 0) < time() + 60) {
                $response = Http::asForm()->connectTimeout(3)->timeout(15)->post('https://oauth2.googleapis.com/token', [
                    'client_id' => config('gmail.client_id'), 'client_secret' => config('gmail.client_secret'),
                    'refresh_token' => $credentials['refresh_token'], 'grant_type' => 'refresh_token',
                ]);
                if (! $response->successful() || ! $response->json('access_token')) {
                    if ($response->json('error') === 'invalid_grant') {
                        $account->connection->update(['status' => 'error', 'last_error' => 'Google authorization expired or was revoked. Disconnect and reconnect Gmail.']);
                    }
                    throw new GmailPaused('Google authorization needs attention.');
                }
                $credentials['access_token'] = $response->json('access_token');
                $credentials['expires_at'] = time() + (int) $response->json('expires_in', 3600);
                $account->update(['credentials' => $credentials]);
            }
            return $credentials['access_token'];
        });
    }

    public function call(GmailAccount $account, string $tool, array $arguments): array
    {
        if (! in_array($tool, ['search_threads', 'get_thread', 'get_message', 'reply'], true)) {
            throw new GmailPaused('Unsupported Gmail operation.');
        }
        $key = hash('sha256', json_encode([$tool, $arguments]));
        return Cache::lock('gmail-call:'.$account->id.':'.$key, 45)->block(2, function () use ($account, $tool, $arguments, $key): array {
            $account->refresh();
            if ($account->connection->status !== 'active') {
                throw new GmailPaused('Gmail is disconnected or paused.');
            }
            $call = $account->calls()->firstOrCreate(['call_key' => $key], ['tool' => $tool, 'payload' => ['arguments' => $arguments], 'status' => 'ready']);
            if ($tool === 'reply' && $call->status === 'complete') {
                return $call->payload['output'];
            }
            if (in_array($call->status, ['unknown', 'sending', 'denied'], true)) {
                throw new GmailPaused('Gmail operation needs manual review.');
            }
            $payload = $call->payload;
            if ($call->status === 'approval' && $call->updated_at->lt(now()->subDays(6))) {
                unset($payload['choice'], $payload['challenge']);
                $call->update(['status' => 'ready', 'payload' => $payload]);
            }
            if ($call->status === 'approval' && empty($payload['choice'])) {
                throw new GmailPaused('Google approval is required in Gmail settings.');
            }
            $params = ['name' => $tool, 'arguments' => $arguments, '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientInfo' => ['name' => 'Legatus', 'version' => '1.0.0'],
                'io.modelcontextprotocol/clientCapabilities' => ['elicitation' => ['form' => (object) []]],
            ]];
            if (isset($payload['choice'], $payload['challenge']['requestState'])) {
                $params['requestState'] = $payload['challenge']['requestState'];
                $params['inputResponses'] = ['approval_choice' => ['action' => 'accept', 'content' => ['approval_choice' => $payload['choice']]]];
            }
            $token = $this->token($account);
            if ($tool === 'reply') {
                $call->update(['status' => 'sending']); // Never automatically replay an ambiguous write.
            }
            try {
                // Stateless MCP requires HTTP routing headers to match the JSON body on every call,
                // including approval replays. Missing headers cause HTTP 400 / HeaderMismatch (-32020).
                $response = Http::withToken($token)->withHeaders([
                    'Accept' => 'application/json, text/event-stream',
                    'MCP-Protocol-Version' => $params['_meta']['io.modelcontextprotocol/protocolVersion'],
                    'Mcp-Method' => 'tools/call',
                    'Mcp-Name' => $params['name'],
                ])
                    ->connectTimeout(3)->timeout(20)->post('https://gmailmcp.googleapis.com/mcp/v1', [
                        'jsonrpc' => '2.0', 'id' => $call->id, 'method' => 'tools/call', 'params' => $params,
                    ]);
                $rpc = $response->json();
                if (! is_array($rpc)) {
                    foreach (preg_split('/\r?\n/', $response->body()) as $line) {
                        if (str_starts_with($line, 'data:')) {
                            $candidate = json_decode(trim(substr($line, 5)), true);
                            if (is_array($candidate) && ($candidate['id'] ?? null) === $call->id) { $rpc = $candidate; }
                        }
                    }
                }
                if (! $response->successful() || ! is_array($rpc) || isset($rpc['error'])) {
                    throw new \RuntimeException('Gmail transport failed.');
                }
                $result = $rpc['result'] ?? [];
                if (($result['resultType'] ?? '') === 'input_required') {
                    $call->update(['status' => 'approval', 'payload' => ['arguments' => $arguments, 'challenge' => $result]]);
                    throw new GmailPaused('Google approval is required in Gmail settings.');
                }
                if (($result['isError'] ?? false) === true) {
                    $call->update(['status' => 'denied']);
                    throw new GmailPaused('Google denied this operation. Review Gmail settings.');
                }
                $output = $result['structuredContent'] ?? null;
                if (! is_array($output)) {
                    $content = collect($result['content'] ?? [])->firstWhere('type', 'text');
                    $output = json_decode($content['text'] ?? '', true);
                }
                if (! is_array($output) || ($tool === 'reply' && empty($output['id']))) {
                    throw new \RuntimeException('Incomplete Gmail result.');
                }
                if ($tool === 'reply') {
                    $call->update(['status' => 'complete', 'payload' => ['arguments' => $arguments, 'output' => $output]]);
                } else {
                    $call->delete(); // Do not cache mailbox reads or stale consent decisions.
                }
                return $output;
            } catch (GmailPaused $e) {
                throw $e;
            } catch (\Throwable) {
                if ($tool === 'reply') { $call->update(['status' => 'unknown']); }
                throw new GmailPaused('Gmail delivery or connection is unconfirmed. Review before retrying.');
            }
        });
    }
}
