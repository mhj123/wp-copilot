<?php
/**
 * Voice capture: audio in, transcript out.
 *
 * GUARDRAILS: this endpoint only TRANSCRIBES. It never creates or edits a post.
 * The browser shows the transcript in an editable box and the user explicitly
 * saves it (via the normal /items/create endpoint) or discards it. The audio is
 * sent to the speech-to-text API and is not stored anywhere on this site.
 * Uses the same OpenAI key as embeddings (wcp_openai_api_key).
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_Voice {

    const MODEL     = 'gpt-4o-transcribe';
    const MAX_BYTES = 12582912; // 12 MB — ~5 min of compressed audio, well under the API's 25 MB cap.

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function is_available() {
        return (bool) get_option('wcp_openai_api_key', '');
    }

    /** POST /voice/transcribe — multipart field "audio". Returns {success, text}. */
    public function rest_transcribe($request) {
        // Swallow any stray PHP warning/notice output so it can't corrupt the JSON reply
        // (a broken body shows up on the client as an opaque "HTTP 502").
        ob_start();
        try {
            $result = $this->transcribe($request);
        } catch (\Throwable $e) {
            error_log('[wcp voice] exception: ' . $e->getMessage());
            $result = new WP_Error('wcp_voice_exception', 'Server error while transcribing: ' . $e->getMessage(), array('status' => 500));
        }
        $stray = ob_get_clean();
        if ($stray !== '' && $stray !== false) {
            error_log('[wcp voice] suppressed output: ' . substr(trim($stray), 0, 500));
        }
        return $result;
    }

    private function transcribe($request) {
        $key = get_option('wcp_openai_api_key', '');
        if (!$key) {
            return new WP_Error('wcp_voice_not_configured', 'Voice capture needs an OpenAI API key (Settings → Work Copilot).', array('status' => 400));
        }

        $files = $request->get_file_params();
        $file  = $files['audio'] ?? null;
        if (!$file || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return new WP_Error('wcp_voice_no_audio', 'No audio received.', array('status' => 400));
        }
        if (!empty($file['error'])) {
            return new WP_Error('wcp_voice_upload_error', 'Audio upload failed.', array('status' => 400));
        }
        if ((int) $file['size'] > self::MAX_BYTES) {
            return new WP_Error('wcp_voice_too_big', 'Recording is too long — keep it under about 5 minutes.', array('status' => 413));
        }
        if ((int) $file['size'] < 1000) {
            return new WP_Error('wcp_voice_too_short', 'Recording was empty — try again.', array('status' => 400));
        }

        $bytes = file_get_contents($file['tmp_name']);
        $mime  = strtolower((string) ($file['type'] ?? ''));
        $ext   = 'webm';
        if (strpos($mime, 'mp4') !== false || strpos($mime, 'aac') !== false || strpos($mime, 'm4a') !== false) {
            $ext = 'mp4';
        } elseif (strpos($mime, 'ogg') !== false) {
            $ext = 'ogg';
        } elseif (strpos($mime, 'wav') !== false) {
            $ext = 'wav';
        } elseif (strpos($mime, 'mpeg') !== false || strpos($mime, 'mp3') !== false) {
            $ext = 'mp3';
        }

        // Vocabulary hint: page/heading names help with project jargon. Bounded.
        $hint = $this->vocabulary_hint();

        $boundary = 'wcp' . wp_generate_password(24, false);
        $fields   = array('model' => self::MODEL, 'response_format' => 'json');
        if ($hint) {
            $fields['prompt'] = $hint;
        }
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"voice.{$ext}\"\r\nContent-Type: audio/{$ext}\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";

        $response = wp_remote_post('https://api.openai.com/v1/audio/transcriptions', array(
            'timeout' => 90,
            'headers' => array(
                'Authorization' => 'Bearer ' . $key,
                'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
            ),
            'body' => $body,
        ));
        if (is_wp_error($response)) {
            error_log('[wcp voice] http error: ' . $response->get_error_message());
            return new WP_Error('wcp_voice_failed', 'Could not reach the transcription service: ' . $response->get_error_message(), array('status' => 502));
        }
        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($data) || !isset($data['text'])) {
            $msg = $data['error']['message'] ?? ('Transcription service returned HTTP ' . $code . '.');
            error_log(sprintf('[wcp voice] upstream %d (%d bytes, %s): %s', $code, (int) $file['size'], $mime, substr(wp_remote_retrieve_body($response), 0, 300)));
            return new WP_Error('wcp_voice_failed', sprintf('%s (service HTTP %d; %d KB, %s)', sanitize_text_field($msg), $code, round($file['size'] / 1024), $mime ?: 'unknown type'), array('status' => 502));
        }

        $text = trim(sanitize_textarea_field((string) $data['text']));

        WCP_AI_Logger::instance()->log_action('voice_transcribe', array(
            'model'         => self::MODEL,
            'prompt'        => 'Transcribe voice note',
            'input_context' => array('bytes' => (int) $file['size'], 'format' => $ext, 'vocabulary_hint' => (bool) $hint),
            'output'        => array('text' => $text),
        ));

        return rest_ensure_response(array('success' => true, 'text' => $text));
    }

    private function vocabulary_hint() {
        $names = array();
        foreach (WCP_Taxonomy_Sync::get_all_contexts() as $t) {
            $names[] = html_entity_decode($t->name);
            if (strlen(implode(', ', $names)) > 400) {
                break;
            }
        }
        $names = array_unique($names);
        return $names ? 'Names that may be mentioned: ' . mb_substr(implode(', ', $names), 0, 450) . '.' : '';
    }
}
