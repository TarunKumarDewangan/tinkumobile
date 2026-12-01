<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    protected $botToken;
    protected $chatId;
    protected $channelId;
    protected $pendingGroupId;

    public function __construct()
    {
        $settings = \App\Models\Setting::whereIn('key', ['TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID', 'TELEGRAM_CHANNEL_ID', 'TELEGRAM_PENDING_GROUP_ID'])->pluck('value', 'key');

        $this->botToken       = $settings['TELEGRAM_BOT_TOKEN'] ?? env('TELEGRAM_BOT_TOKEN');
        $this->chatId         = $settings['TELEGRAM_CHAT_ID'] ?? env('TELEGRAM_CHAT_ID');
        $this->channelId      = $settings['TELEGRAM_CHANNEL_ID'] ?? env('TELEGRAM_CHANNEL_ID');
        $this->pendingGroupId = $settings['TELEGRAM_PENDING_GROUP_ID'] ?? env('TELEGRAM_PENDING_GROUP_ID');
    }

    public function isConfigured()
    {
        return !empty($this->botToken) && (!empty($this->chatId) || !empty($this->channelId));
    }

    /**
     * Send a message to a specific chat/channel ID.
     *
     * @param string $chatId Telegram chat ID, or @channelusername for public channels
     * @param string $message The text message to send (Markdown formatting supported)
     * @return bool
     */
    protected function sendMessage($chatId, $message)
    {
        try {
            $url = "https://api.telegram.org/bot{$this->botToken}/sendMessage";

            $response = Http::post($url, [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'Markdown',
            ]);

            if ($response->successful() && ($response->json('ok') === true)) {
                return true;
            }

            Log::error('Telegram API Error Response', ['chat_id' => $chatId, 'response' => $response->json()]);
            return false;

        } catch (\Exception $e) {
            Log::error('Telegram API Exception', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Send a file attachment to a specific chat/channel ID.
     *
     * @param string $chatId Telegram chat ID, or @channelusername for public channels
     * @param string $filename Name Telegram will show for the attachment (e.g. "report.html")
     * @param string $content Raw file bytes/content
     * @param string $caption Optional short caption shown above the attachment
     * @return bool
     */
    protected function sendDocument($chatId, $filename, $content, $caption = '')
    {
        try {
            $url = "https://api.telegram.org/bot{$this->botToken}/sendDocument";

            $response = Http::timeout(30)->attach('document', $content, $filename)
                ->post($url, array_filter([
                    'chat_id' => $chatId,
                    'caption' => $caption,
                ]));

            if ($response->successful() && ($response->json('ok') === true)) {
                return true;
            }

            // ->json() is null for a non-JSON response (e.g. a host-level
            // 502/504 HTML error page), which used to log as an unhelpful
            // 'response' => null — log the raw status + body too so a
            // failure here is actually diagnosable from the log alone.
            Log::error('Telegram sendDocument API Error Response', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'response' => $response->json(),
                'body' => $response->body(),
            ]);
            return false;

        } catch (\Exception $e) {
            Log::error('Telegram sendDocument API Exception', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Send a file from disk to the broadcast channel (falls back to the
     * owner's chat when no channel is set). Streams the file, so big backups
     * don't have to sit in memory. Telegram bots can send up to 50 MB.
     */
    public function sendFileToChannel(string $path, string $filename, string $caption = ''): bool
    {
        $target = $this->channelId ?: $this->chatId;
        if (empty($this->botToken) || empty($target)) {
            Log::warning('Telegram channel not configured. File not sent.', ['file' => $filename]);
            return false;
        }
        try {
            $fh = fopen($path, 'rb');
            $response = Http::timeout(300)->attach('document', $fh, $filename)
                ->post("https://api.telegram.org/bot{$this->botToken}/sendDocument", array_filter([
                    'chat_id' => $target,
                    'caption' => mb_substr($caption, 0, 1000),
                ]));
            if (is_resource($fh)) fclose($fh);
            if ($response->successful() && $response->json('ok') === true) return true;
            Log::error('Telegram sendFileToChannel failed', ['file' => $filename, 'status' => $response->status(), 'body' => $response->body()]);
            return false;
        } catch (\Exception $e) {
            Log::error('Telegram sendFileToChannel exception', ['file' => $filename, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Send a file attachment to the dedicated Pending Balance / Promise to
     * Pay group — same target as sendToPendingGroup(), for the one-file HTML
     * report alternative to the chunked text messages.
     */
    public function sendDocumentToPendingGroup($filename, $content, $caption = '')
    {
        if (empty($this->botToken) || empty($this->pendingGroupId)) {
            Log::warning('Telegram Pending Balance group not configured. Document not sent.');
            return false;
        }

        return $this->sendDocument($this->pendingGroupId, $filename, $content, $caption);
    }

    /**
     * Send a message to every configured recipient — the owner's personal chat and/or
     * a broadcast channel. Returns true if it reached at least one of them.
     *
     * @param string $message The text message to send (Markdown formatting supported)
     * @return bool
     */
    public function sendToOwner($message)
    {
        if (empty($this->botToken) || (empty($this->chatId) && empty($this->channelId))) {
            Log::warning('Telegram bot not configured. Message not sent.');
            return false;
        }

        $sent = false;
        if (!empty($this->chatId)) {
            $sent = $this->sendMessage($this->chatId, $message) || $sent;
        }
        if (!empty($this->channelId)) {
            $sent = $this->sendMessage($this->channelId, $message) || $sent;
        }

        return $sent;
    }

    /**
     * Send a message to the dedicated Pending Balance / Promise to Pay group —
     * a separate chat from sendToOwner's targets, so this daily list doesn't
     * mix in with the other owner alerts.
     */
    public function sendToPendingGroup($message)
    {
        if (empty($this->botToken) || empty($this->pendingGroupId)) {
            Log::warning('Telegram Pending Balance group not configured. Message not sent.');
            return false;
        }

        return $this->sendMessage($this->pendingGroupId, $message);
    }

    public function isPendingGroupConfigured()
    {
        return !empty($this->botToken) && !empty($this->pendingGroupId);
    }
}
