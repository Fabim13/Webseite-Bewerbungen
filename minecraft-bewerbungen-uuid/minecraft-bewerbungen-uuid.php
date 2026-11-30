<?php
/*
Plugin Name: Minecraft Bewerbungen (UUID)
Description: Sicheres Bewerbungssystem für Minecraft Java/Bedrock mit Admin-Annahme/Ablehnung, E-Mail-Benachrichtigungen und Whitelist-Webhook (inkl. Whitelist-Entfernen), E-Mail-Feld ein-/ausblendbar und optional/pflicht, optionaler Discord-Name, interne Admin-Notizen, Duplikatsschutz bei offenen Bewerbungen, Backend-Suche, mobil-freundliche Detailseite pro Bewerbung, farbcodierte Webhook-Status-Anzeige. Enthält zusätzlich ein eigenständiges, vom WordPress-Login getrenntes Frontend-Portal mit eigenen Konten/Rollen (Administrator/Moderator) zur Bewerbungsverwaltung direkt auf der Website.
Version: 3.25.0
Author: Serverteam
Requires at least: 5.8
Requires PHP: 7.2
*/

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Gemeinsam von MC_Bewerbungen_Safe_Plugin (WordPress-Backend) und
 * MCB_Frontend_Portal (eigenständiges Bewerbungspanel) genutzte Logik für
 * Einstellungen sowie die Whitelist-Webhook-/Datei-Prüfung. Beide Oberflächen
 * arbeiten auf denselben Daten (dieselbe Options-Tabelle); diese Logik lag
 * zuvor doppelt vor, wodurch Änderungen leicht auseinanderlaufen konnten
 * (z. B. fehlte eine Fehlererkennung zeitweise nur im Portal). Enthält
 * bewusst keine WordPress-Hooks/Menüs - das bleibt Sache der beiden Klassen.
 */
final class MCB_Whitelist_Support {

    const OPTION_NAME = 'mc_bewerbungen_safe_settings';

    public static function responses_table() {
        global $wpdb;
        return $wpdb->prefix . 'mc_bewerbungen_responses';
    }

    /**
     * Legt die Protokoll-Tabelle für gesehene Whitelist-Rückmeldungen an
     * (dbDelta ist idempotent, kann gefahrlos mehrfach aufgerufen werden -
     * wird von beiden Plugin-Klassen bei der Aktivierung aufgerufen).
     */
    public static function install_responses_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();
        $table = self::responses_table();

        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            edition varchar(20) NOT NULL DEFAULT '',
            action varchar(20) NOT NULL DEFAULT '',
            source varchar(20) NOT NULL DEFAULT '',
            success varchar(10) NOT NULL DEFAULT '',
            text_hash char(32) NOT NULL,
            example_text text NOT NULL,
            occurrences bigint(20) unsigned NOT NULL DEFAULT 1,
            first_seen datetime NOT NULL,
            last_seen datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY pattern (edition,action,source,text_hash)
        ) $charset_collate;");
    }

    /**
     * Ersetzt den Spielernamen und Zeitstempel-artige Fragmente durch feste
     * Platzhalter, damit gleiche Meldungsmuster unterschiedlicher Bewerbungen
     * (die sich nur im Namen/Zeitpunkt unterscheiden) im Protokoll zu einem
     * Eintrag zusammengefasst werden, statt die Tabelle mit quasi-eindeutigen
     * Texten vollzumüllen.
     */
    private static function normalize_response_text($text, $minecraft_name) {
        $text = trim((string) $text);

        if ($minecraft_name !== '') {
            $text = str_ireplace($minecraft_name, '{name}', $text);
        }

        $text = preg_replace('/\[\d{1,2}:\d{2}:\d{2}[^\]]*\]/', '[{time}]', $text);
        $text = preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }

    /**
     * Hält jede unterschiedliche Whitelist-Rückmeldung (Webhook oder
     * Server-Log) fest - normalisiert und dedupliziert, mit Zähler sowie
     * erstem/letztem Auftreten. Dient als Übersicht, welche Formulierungen der
     * Root-Server tatsächlich verwendet, um die Erfolgs-/Fehler-Erkennung
     * gezielt nachschärfen zu können, statt auf Zuruf zu raten.
     */
    public static function log_response($application, $action, $source, $raw_text, $success_code) {
        $raw_text = trim((string) $raw_text);
        if ($raw_text === '') {
            return;
        }

        global $wpdb;
        $table = self::responses_table();
        $edition = isset($application->edition) ? $application->edition : '';
        $normalized = self::normalize_response_text($raw_text, isset($application->minecraft_name) ? $application->minecraft_name : '');
        if ($normalized === '') {
            return;
        }
        $hash = md5($normalized);
        $now = current_time('mysql');

        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE edition = %s AND action = %s AND source = %s AND text_hash = %s",
            $edition, $action, $source, $hash
        ));

        if ($existing_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET occurrences = occurrences + 1, last_seen = %s, success = %s WHERE id = %d",
                $now, $success_code, (int) $existing_id
            ));
            return;
        }

        $wpdb->insert($table, array(
            'edition' => $edition,
            'action' => $action,
            'source' => $source,
            'success' => $success_code,
            'text_hash' => $hash,
            'example_text' => $normalized,
            'occurrences' => 1,
            'first_seen' => $now,
            'last_seen' => $now,
        ), array('%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s'));
    }

    public static function get_settings() {
        $defaults = array(
            'email_field_enabled' => '1',
            'email_required' => '0',
            'real_name_required' => '1',
            'age_input_mode' => 'birthdate',
            'prevent_duplicate_pending' => '1',
            'admin_notify_enabled' => '0',
            'admin_notify_email' => '',
            'admin_notify_subject' => '',
            'admin_notify_message' => '',
            'discord_notify_enabled' => '0',
            'discord_webhook_url' => '',
            'discord_message' => '',
            'from_name' => '',
            'from_email' => '',
            'webhook_url' => '',
            'webhook_secret' => '',
            'webhook_success_text' => '',
            'webhook_failed_text' => '',
            'webhook_warning_text' => '',
            'webhook_hide_message' => '0',
            'whitelist_json_path' => '',
            'server_log_path' => '',
            'whitelist_autocheck_enabled' => '1',
            'accepted_subject' => 'Deine Bewerbung wurde angenommen',
            'accepted_message' => "Hallo {minecraft_name},\n\nvielen Dank für deine Bewerbung. Du wurdest angenommen.\n\nViel Spaß auf dem Server!\n\nDein Serverteam",
            'rejected_subject' => 'Deine Bewerbung wurde abgelehnt',
            'rejected_message' => "Hallo {minecraft_name},\n\nvielen Dank für deine Bewerbung. Leider wurde deine Bewerbung abgelehnt.\n\nViele Grüße\nDein Serverteam",
            'custom_question_1' => '',
            'custom_question_2' => '',
            'custom_question_3' => '',
            'custom_question_4' => '',
            'custom_question_5' => '',
            'custom_question_1_required' => '0',
            'custom_question_2_required' => '0',
            'custom_question_3_required' => '0',
            'custom_question_4_required' => '0',
            'custom_question_5_required' => '0',
        );

        return wp_parse_args(get_option(self::OPTION_NAME, array()), $defaults);
    }

    /**
     * Dekodiert die in custom_answers gespeicherte JSON-Liste zu einem Array
     * aus ['question' => ..., 'answer' => ...]. Liefert ein leeres Array bei
     * fehlendem/ungültigem Inhalt (z. B. alte Bewerbungen ohne diese Spalte).
     */
    public static function decode_custom_answers($raw) {
        if (empty($raw)) {
            return array();
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return array();
        }

        $result = array();
        foreach ($decoded as $entry) {
            if (!empty($entry['question'])) {
                $result[] = array(
                    'question' => $entry['question'],
                    'answer' => isset($entry['answer']) ? $entry['answer'] : '',
                );
            }
        }

        return $result;
    }

    /**
     * Baut den Whitelist-Befehl. Bei Bedrock wird - sofern bereits ermittelt -
     * die Floodgate-UUID statt des Gamertags verwendet (siehe
     * ensure_bedrock_uuid()), da Gamertags Leerzeichen enthalten und jederzeit
     * geändert werden können, die UUID (aus der XUID) dagegen stabil ist.
     */
    public static function webhook_command($application, $action = 'add') {
        if ($application->edition === 'bedrock') {
            $target = !empty($application->bedrock_uuid) ? $application->bedrock_uuid : $application->minecraft_name;
            return 'fwhitelist ' . $action . ' ' . $target;
        }
        return 'whitelist ' . $action . ' ' . $application->minecraft_name;
    }

    /**
     * Legt die Spalte "bedrock_uuid" in der Bewerbungstabelle an, falls sie fehlt.
     */
    public static function ensure_uuid_column() {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        global $wpdb;
        $table = $wpdb->prefix . 'minecraft_applications';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return;
        }
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}", 0);
        if (is_array($columns) && !in_array('bedrock_uuid', $columns, true)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN bedrock_uuid varchar(36) NOT NULL DEFAULT ''");
        }
    }

    /**
     * Wandelt eine Xbox-XUID in die Floodgate-UUID um. Floodgate bildet diese
     * als new UUID(0, xuid), also "00000000-0000-0000-" + XUID als 16-stellige
     * Hexzahl.
     */
    public static function floodgate_uuid_from_xuid($xuid) {
        $xuid = (string) $xuid;
        if (!preg_match('/^\d{1,19}$/', $xuid) || PHP_INT_SIZE < 8) {
            return null;
        }
        $hex = str_pad(dechex((int) $xuid), 16, '0', STR_PAD_LEFT);
        return '00000000-0000-0000-' . substr($hex, 0, 4) . '-' . substr($hex, 4);
    }

    /**
     * Ermittelt über die öffentliche GeyserMC-API die XUID zum Gamertag und
     * liefert die daraus berechnete Floodgate-UUID, oder null, wenn der
     * Gamertag nicht gefunden wurde bzw. die API nicht erreichbar ist.
     */
    public static function lookup_bedrock_uuid($gamertag) {
        $gamertag = ltrim(trim((string) $gamertag), '.');
        if ($gamertag === '') {
            return null;
        }

        $response = wp_remote_get('https://api.geysermc.org/v2/xbox/xuid/' . rawurlencode($gamertag), array(
            'timeout' => 8,
            'headers' => array('Accept' => 'application/json'),
        ));

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($data) || !isset($data['xuid'])) {
            return null;
        }

        return self::floodgate_uuid_from_xuid($data['xuid']);
    }

    /**
     * Sorgt dafür, dass eine Bedrock-Bewerbung ihre Floodgate-UUID kennt:
     * fehlt sie noch, wird sie über lookup_bedrock_uuid() ermittelt und in der
     * Datenbank gespeichert. Fehlgeschlagene Abfragen werden 10 Minuten
     * zwischengespeichert, damit nicht jeder Seitenaufruf die API erneut fragt
     * ($force umgeht diese Sperre, z. B. direkt beim Annehmen).
     * Gibt die (ggf. ergänzte) Bewerbung zurück.
     */
    public static function ensure_bedrock_uuid($application, $force = false) {
        if (!$application || $application->edition !== 'bedrock' || !empty($application->bedrock_uuid)) {
            return $application;
        }

        self::ensure_uuid_column();

        $fail_key = 'mcb_uuid_fail_' . md5(strtolower($application->minecraft_name));
        if (!$force && get_transient($fail_key)) {
            return $application;
        }

        $uuid = self::lookup_bedrock_uuid($application->minecraft_name);
        if ($uuid === null) {
            set_transient($fail_key, 1, 10 * MINUTE_IN_SECONDS);
            return $application;
        }

        delete_transient($fail_key);

        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'minecraft_applications',
            array('bedrock_uuid' => $uuid),
            array('id' => (int) $application->id),
            array('%s'),
            array('%d')
        );

        $application->bedrock_uuid = $uuid;
        return $application;
    }

    /**
     * Wertet die Rohantwort des Whitelist-Webhooks aus und liefert ein sauberes Ergebnis:
     * - 'success': true = Erfolg erkannt, false = Fehler erkannt, null = nicht eindeutig
     * - 'text': eine saubere, kurze Anzeige-Nachricht (nie rohes JSON mit {}/"")
     *
     * Erkennt sowohl JSON-Antworten (Felder success/ok/status + message/output/error/reason)
     * als auch Klartext-Antworten wie "Unknown player" oder "Added NAME to the whitelist".
     */
    public static function interpret_webhook_response($raw_body) {
        $result = array('success' => null, 'text' => null);

        if ($raw_body === '') {
            return $result;
        }

        $decoded = json_decode($raw_body, true);

        if (is_array($decoded)) {
            if (array_key_exists('success', $decoded)) {
                $result['success'] = (bool) $decoded['success'];
            } elseif (array_key_exists('ok', $decoded)) {
                $result['success'] = (bool) $decoded['ok'];
            } elseif (isset($decoded['status']) && is_string($decoded['status'])) {
                $status = strtolower($decoded['status']);
                if (in_array($status, array('ok', 'success', 'done', 'whitelisted'), true)) {
                    $result['success'] = true;
                } elseif (in_array($status, array('failed', 'error', 'fail'), true)) {
                    $result['success'] = false;
                }
            }

            foreach (array('message', 'output', 'error', 'reason') as $key) {
                if (isset($decoded[$key]) && is_string($decoded[$key]) && trim($decoded[$key]) !== '') {
                    $result['text'] = trim($decoded[$key]);
                    break;
                }
            }

            if ($result['text'] !== null) {
                return self::clarify_not_found($result);
            }
        }

        // Kein verwertbares JSON (oder JSON ohne Textfeld) – Klartext-Antwort verwenden
        $clean = trim(wp_strip_all_tags($raw_body));
        $result['text'] = $clean !== '' ? $clean : null;

        if ($result['success'] === null && $result['text'] !== null) {
            $generic_failure_phrases = array(
                'error', 'fehler', 'failed', 'fehlgeschlagen',
                'kein eindeutiger erfolg', 'no clear success', 'no definitive success',
            );

            foreach (array_merge(self::not_found_phrases(), $generic_failure_phrases) as $phrase) {
                if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/i', $result['text'])) {
                    $result['success'] = false;
                    break;
                }
            }

            if ($result['success'] === null) {
                $success_phrases = array(
                    'added .* to the whitelist', 'has been added to the whitelist',
                    'zur whitelist hinzugefügt', 'hinzugefügt',
                    'whitelisted', 'erfolgreich',
                );

                foreach ($success_phrases as $phrase) {
                    if (preg_match('/' . $phrase . '/i', $result['text'])) {
                        $result['success'] = true;
                        break;
                    }
                }
            }
        }

        return self::clarify_not_found($result);
    }

    /**
     * Formulierungen, die eindeutig bedeuten "dieser Spielername existiert nicht"
     * (im Gegensatz zu generischen Fehlern wie Verbindungsproblemen). Wird sowohl
     * zur Fehler-Erkennung als auch für die Klartext-Meldung in
     * clarify_not_found() genutzt.
     */
    private static function not_found_phrases() {
        return array(
            'unknown player', 'unbekannter spieler', 'does not exist', 'existiert nicht',
            'not found', 'nicht gefunden', 'no such player', 'kein spieler gefunden',
            'invalid player', 'ungültiger spieler',
            "couldn't find", 'could not find', "can't find", 'cannot find', 'can not find',
            'unable to find', 'no such profile', 'no profile', 'profile not found',
            'kein profil gefunden', 'konnte nicht gefunden werden',
        );
    }

    /**
     * Ersetzt bei einem eindeutig als "Spieler existiert nicht" erkannten Fehler
     * (z. B. "Couldn't find profile with name: X" bei Java) die rohe
     * Server-Antwort durch eine klare, verständliche Meldung - die ursprüngliche
     * Antwort bleibt als Zusatzinfo dabei, damit bei der Fehlersuche nichts
     * verloren geht.
     */
    private static function clarify_not_found($result) {
        if ($result['success'] !== false || $result['text'] === null) {
            return $result;
        }

        foreach (self::not_found_phrases() as $phrase) {
            if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/i', $result['text'])) {
                $result['text'] = 'Ungültiger Minecraft-Name (Spieler nicht gefunden). Serverantwort: "' . $result['text'] . '"';
                break;
            }
        }

        return $result;
    }

    /**
     * Liest den Whitelist-Status direkt aus der lokalen whitelist.json (nur wenn
     * WordPress auf demselben Server läuft und der Pfad in den Einstellungen
     * hinterlegt ist). Zuverlässiger als der Webhook, weil unabhängig davon, ob
     * das Root-Server-Skript die Aktion "check" unterstützt, und deckt auch den
     * Fall ab, dass ein Spieler direkt am Server-Panel whitelistet wurde.
     *
     * Bedrock-Spieler (per Geyser/Floodgate) landen in derselben whitelist.json,
     * aber mit vorangestelltem Floodgate-Präfix "." vor dem Namen - das wird beim
     * Abgleich berücksichtigt.
     *
     * Gibt null zurück, wenn diese Prüfung nicht anwendbar ist (kein Pfad
     * hinterlegt), sonst ein Array mit 'success' (true/false/null) und 'message'.
     */
    public static function read_local_whitelist_status($settings, $application) {
        $path = trim($settings['whitelist_json_path']);

        if ($path === '') {
            return null;
        }

        if (!is_readable($path)) {
            return array('success' => null, 'message' => 'Lokale whitelist.json nicht lesbar (Pfad prüfen): ' . $path);
        }

        $raw = file_get_contents($path);
        $data = json_decode((string) $raw, true);

        if (!is_array($data)) {
            return array('success' => null, 'message' => 'Lokale whitelist.json enthält kein gültiges JSON.');
        }

        $expected_name = $application->edition === 'bedrock' ? '.' . $application->minecraft_name : $application->minecraft_name;
        $expected_uuid = ($application->edition === 'bedrock' && !empty($application->bedrock_uuid)) ? $application->bedrock_uuid : '';

        foreach ($data as $entry) {
            if ($expected_uuid !== '' && is_array($entry) && isset($entry['uuid']) && strcasecmp((string) $entry['uuid'], $expected_uuid) === 0) {
                return array('success' => true, 'message' => 'Laut lokaler whitelist.json aktuell gelistet (UUID ' . $expected_uuid . ').');
            }
        }

        foreach ($data as $entry) {
            if (is_array($entry) && isset($entry['name']) && strcasecmp((string) $entry['name'], $expected_name) === 0) {
                return array('success' => true, 'message' => 'Laut lokaler whitelist.json aktuell gelistet (als "' . $expected_name . '").');
            }
        }

        return array('success' => false, 'message' => 'Laut lokaler whitelist.json aktuell NICHT gelistet.');
    }

    /**
     * Liefert die aktuelle Dateigröße der Server-Log-Datei (für den
     * Vorher/Nachher-Vergleich in read_command_log_result()), oder null, wenn
     * kein Pfad hinterlegt oder die Datei nicht lesbar ist.
     */
    public static function server_log_size($settings) {
        $path = trim($settings['server_log_path']);

        if ($path === '' || !is_readable($path)) {
            return null;
        }

        clearstatcache(true, $path);
        $size = filesize($path);

        return $size === false ? null : $size;
    }

    /**
     * Liest die seit $size_before neu an die Server-Log-Datei angehängten
     * Zeilen und wertet sie mit derselben Erkennung wie Webhook-Antworten aus
     * (interpret_webhook_response()) - das erfasst auch Meldungen wie die
     * Floodgate-XUID-Fehler, die laut GeyserMC/Floodgate#261 nicht zuverlässig
     * über RCON zurückgegeben werden, aber immer im Log landen.
     *
     * Wartet vor dem Lesen kurz (2 Sekunden), weil der eigentliche
     * Whitelist-Befehl serverseitig asynchron in einem Thread-Pool ausgeführt
     * wird und die Log-Zeile deshalb erst kurz nach dem Absenden erscheint.
     *
     * Gibt null zurück, wenn keine Aussage möglich ist (kein Pfad, $size_before
     * unbekannt, keine neuen Zeilen, oder die neuen Zeilen ergeben kein
     * eindeutiges Ergebnis), sonst ein Array mit 'success' (true/false) und
     * 'message'.
     */
    public static function read_command_log_result($settings, $application, $action, $size_before) {
        $path = trim($settings['server_log_path']);

        if ($path === '' || $size_before === null || !is_readable($path)) {
            return null;
        }

        sleep(2);

        clearstatcache(true, $path);
        $size_after = filesize($path);

        if ($size_after === false || $size_after <= $size_before) {
            return null;
        }

        $handle = fopen($path, 'r');
        if (!$handle) {
            return null;
        }

        fseek($handle, $size_before);
        $new_content = fread($handle, $size_after - $size_before);
        fclose($handle);

        if ($new_content === false || trim($new_content) === '') {
            return null;
        }

        $interpreted = self::interpret_webhook_response($new_content);
        self::log_response($application, $action, 'log', $new_content, self::success_to_code($interpreted['success']));

        if ($interpreted['success'] === null) {
            return null;
        }

        return array(
            'success' => $interpreted['success'],
            'message' => $interpreted['text'] !== null ? $interpreted['text'] : '',
        );
    }

    /**
     * Sendet einen Add/Remove/Check-Befehl an den Root-Server-Webhook und wertet
     * die Antwort aus. Gibt ein Array mit 'success' (true/false/'warning'/null)
     * und 'message' zurück.
     */
    public static function call_webhook($settings, $application, $action = 'add') {
        if (empty($settings['webhook_url'])) {
            return array('success' => null, 'message' => 'Kein Webhook eingerichtet.');
        }

        $application = self::ensure_bedrock_uuid($application);
        $command = self::webhook_command($application, $action);

        $payload = array(
            'secret' => $settings['webhook_secret'],
            'action' => $action,
            'minecraft_name' => $application->minecraft_name,
            'uuid' => isset($application->bedrock_uuid) ? (string) $application->bedrock_uuid : '',
            'real_name' => isset($application->real_name) ? $application->real_name : '',
            'discord_name' => isset($application->discord_name) ? $application->discord_name : '',
            'edition' => $application->edition,
            'command' => $command,
        );

        $response = wp_remote_post($settings['webhook_url'], array(
            'timeout' => 15,
            'headers' => array('Content-Type' => 'application/json'),
            'body' => wp_json_encode($payload),
        ));

        if (is_wp_error($response)) {
            $message = 'Verbindungsfehler: ' . $response->get_error_message();
            self::log_response($application, $action, 'webhook', $message, '0');
            return array('success' => false, 'message' => $message);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw_body = trim(wp_remote_retrieve_body($response));

        // Antwort auswerten – egal ob HTTP 2xx oder ein Fehlercode wie 500:
        // Immer zuerst versuchen, ein sauberes JSON-Feld (success/ok/status/message) zu lesen,
        // statt den rohen Antwort-Text (mit {}, "", etc.) direkt anzuzeigen.
        $interpreted = self::interpret_webhook_response($raw_body);
        $display_text = $interpreted['text'] !== null ? $interpreted['text'] : '';

        if ($raw_body !== '') {
            self::log_response($application, $action, 'webhook', $raw_body, self::success_to_code($interpreted['success']));
        }

        if (($code < 200 || $code >= 300) && $interpreted['success'] !== true) {
            return array('success' => false, 'message' => $display_text !== '' ? $display_text : ('HTTP ' . $code));
        }

        if ($interpreted['success'] === true) {
            return array('success' => true, 'message' => $display_text !== '' ? $display_text : 'Erfolgreich ausgeführt.');
        }

        if ($interpreted['success'] === false) {
            return array('success' => false, 'message' => $display_text !== '' ? $display_text : 'Fehler laut Server-Antwort.');
        }

        return array('success' => 'warning', 'message' => $display_text !== '' ? $display_text : 'Antwort nicht eindeutig.');
    }

    /**
     * Ein "nicht gefunden" (success === false) aus read_local_whitelist_status()
     * ist bei Bedrock KEIN zuverlässiger Beweis, dass der Spieler nicht (mehr)
     * gelistet ist: Xbox-Gamertags lassen sich jederzeit kostenlos ändern, und
     * Floodgate aktualisiert bereits bestehende whitelist.json-Einträge dabei
     * nachweislich nicht zuverlässig (bekanntes Verhalten, siehe
     * https://github.com/GeyserMC/Floodgate/issues/67). Ein Spieler kann also
     * unter einem alten Gamertag weiterhin gültig gelistet sein, obwohl sein
     * aktueller Name in der Datei keinen Treffer ergibt. Bei Java ist der Name
     * dagegen stabil (Mojang-Konto), ein "nicht gefunden" bleibt dort zuverlässig.
     *
     * Ein tatsächlicher Namenstreffer (success === true) ist dagegen bei beiden
     * Editionen immer zuverlässig - deshalb prüft nur diese Methode den
     * negativen Fall.
     */
    private static function local_absence_is_reliable($application) {
        // Mit bekannter Floodgate-UUID ist der Abgleich unabhängig vom Gamertag.
        return $application->edition !== 'bedrock' || !empty($application->bedrock_uuid);
    }

    /**
     * Ermittelt den aktuellen Whitelist-Status einer angenommenen Bewerbung, ohne
     * einen Add/Remove-Befehl auszuführen. Nutzt vorrangig die lokale
     * whitelist.json (siehe read_local_whitelist_status()), sonst die
     * Webhook-Aktion "check" beim Root-Server. Liefern weder die lokale Datei
     * noch der Webhook ein eindeutiges Ergebnis, werden beide Meldungen
     * zusammen zurückgegeben, damit die Ursache erkennbar bleibt.
     *
     * Gibt ein Array mit 'success' (true/false/'warning'/null) und 'message' zurück.
     */
    public static function resolve_check($settings, $application) {
        $application = self::ensure_bedrock_uuid($application, true);
        $local =self::read_local_whitelist_status($settings, $application);
        $local_is_authoritative = $local !== null && (
            $local['success'] === true
            || ($local['success'] === false && self::local_absence_is_reliable($application))
        );

        if ($local_is_authoritative) {
            return array('success' => $local['success'], 'message' => $local['message']);
        }

        $webhook = self::call_webhook($settings, $application, 'check');

        if ($local !== null && $webhook['success'] === null) {
            return array(
                'success' => 'warning',
                'message' => $local['message'] . ($webhook['message'] !== '' ? ' / ' . $webhook['message'] : ''),
            );
        }

        return $webhook;
    }

    /**
     * Führt einen Add/Remove-Befehl über den Webhook aus und verifiziert das
     * Ergebnis danach zusätzlich über die Server-Log-Datei und die lokale
     * whitelist.json, falls eingerichtet. Das ist nötig, weil viele
     * Root-Server-Skripte nur melden, dass der Befehl technisch ausgeführt
     * wurde (z. B. per RCON), nicht aber, ob Minecraft den Spieler dabei
     * überhaupt gefunden hat - manche Fehler (z. B. Floodgates XUID-Fehler,
     * siehe GeyserMC/Floodgate#261) kommen über RCON nachweislich gar nicht
     * zurück und landen nur im Server-Log. Ist ein Log-Pfad hinterlegt, wird
     * deshalb direkt nach dem Befehl (nach kurzer Wartezeit, da die Ausführung
     * serverseitig asynchron läuft) das seither neu geschriebene Log
     * ausgewertet und ersetzt bei eindeutigem Ergebnis die Webhook-Antwort.
     * Die lokale whitelist.json zeigt danach zusätzlich den tatsächlichen
     * Serverzustand und ist deshalb maßgeblich, wenn sie verfügbar ist.
     *
     * Ausnahme: ein "nicht gefunden" nach einem "add" bei Bedrock (siehe
     * local_absence_is_reliable()) ist nicht zuverlässig genug, um einen
     * gemeldeten Erfolg zu überschreiben - dort bleibt die (ggf. durch das Log
     * bereits verbesserte) Webhook-Antwort maßgeblich.
     *
     * Für alle anderen Aktionen (insbesondere "check") wird unverändert nur
     * call_webhook() genutzt, da dort nichts auszuführen/verifizieren ist.
     */
    public static function execute_and_verify($settings, $application, $action = 'add') {
        $application = self::ensure_bedrock_uuid($application, true);
        $log_size_before = in_array($action, array('add', 'remove'), true)
            ? self::server_log_size($settings)
            : null;

        $webhook = self::call_webhook($settings, $application, $action);

        if (!in_array($action, array('add', 'remove'), true)) {
            return $webhook;
        }

        $log_result = self::read_command_log_result($settings, $application, $action, $log_size_before);
        if ($log_result !== null) {
            // Das Log ist die verlässlichste Quelle für die tatsächliche
            // Server-Antwort - ersetzt die (ggf. leere/unvollständige)
            // Webhook-Antwort, bevor die whitelist.json-Prüfung darauf aufbaut.
            $webhook = $log_result;
        }

        $local = self::read_local_whitelist_status($settings, $application);

        if ($local === null || $local['success'] === null) {
            // Keine lokale Verifizierung möglich (kein Pfad hinterlegt, Datei nicht
            // lesbar oder kein gültiges JSON) - Webhook-Ergebnis unverändert übernehmen.
            return $webhook;
        }

        $should_be_listed = ($action === 'add');

        if ($local['success'] === $should_be_listed) {
            // Lokale Datei bestätigt den gewünschten Zustand - das gilt als Erfolg,
            // unabhängig davon, was der Webhook selbst gemeldet hat.
            return array('success' => true, 'message' => $local['message']);
        }

        if (!$local['success'] && !self::local_absence_is_reliable($application)) {
            // Bedrock + "add" + nicht gefunden: kein zuverlässiger Fehlschlags-Beweis
            // (siehe local_absence_is_reliable()) - Webhook-Ergebnis unverändert
            // übernehmen statt fälschlich auf Fehlschlag zu setzen.
            return $webhook;
        }

        // Datei widerspricht dem Webhook-Ergebnis (z. B. Webhook meldet "Erfolg",
        // der Spieler steht laut Datei aber nicht/weiterhin auf der Liste) - die
        // Datei spiegelt den echten Serverzustand wider und ist deshalb maßgeblich.
        return array(
            'success' => false,
            'message' => $local['message'] . ($webhook['message'] !== '' ? ' (Root-Server meldete: ' . $webhook['message'] . ')' : ''),
        );
    }

    /**
     * Wandelt den kanonischen Erfolgswert (true/false/'warning'/null) in den in
     * der Datenbank/den Templates verwendeten String-Code um ('1'/'0'/'w'/'').
     */
    public static function success_to_code($success) {
        if ($success === true) {
            return '1';
        }
        if ($success === false) {
            return '0';
        }
        if ($success === 'warning') {
            return 'w';
        }
        return '';
    }
}

class MC_Bewerbungen_Safe_Plugin {
    private $table_name;
    private $option_name = 'mc_bewerbungen_safe_settings';
    const WHITELIST_CRON_HOOK = 'mc_bewerbung_daily_whitelist_check';

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'minecraft_applications';

        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));

        add_action(self::WHITELIST_CRON_HOOK, array($this, 'run_scheduled_whitelist_check'));
        // Sicherheitsnetz: register_activation_hook feuert nur bei echtem
        // Deaktivieren+Aktivieren, nicht beim bloßen Hochladen einer neuen ZIP
        // über ein bereits aktives Plugin. Ohne diesen Check würde der Cron-Job
        // nach einem Update per ZIP-Upload nie neu eingeplant.
        add_action('init', array($this, 'maybe_schedule_whitelist_cron'));

        add_shortcode('minecraft_bewerbung', array($this, 'render_form'));

        add_action('admin_menu', array($this, 'add_admin_menu'));

        add_action('admin_post_nopriv_mc_bewerbung_submit', array($this, 'handle_form_submit'));
        add_action('admin_post_mc_bewerbung_submit', array($this, 'handle_form_submit'));

        add_action('admin_post_mc_bewerbung_status', array($this, 'handle_status_action'));
        add_action('admin_post_mc_bewerbung_delete', array($this, 'handle_delete_action'));
        add_action('admin_post_mc_bewerbung_remove', array($this, 'handle_whitelist_remove_action'));
        add_action('admin_post_mc_bewerbung_retry_whitelist', array($this, 'handle_whitelist_retry_action'));
        add_action('admin_post_mc_bewerbung_check_whitelist', array($this, 'handle_whitelist_check_action'));
        add_action('admin_post_mc_bewerbung_mark_manual', array($this, 'handle_whitelist_mark_manual_action'));
        add_action('admin_post_mc_bewerbung_bulk_check', array($this, 'handle_bulk_check_action'));
        add_action('admin_post_mc_bewerbung_note', array($this, 'handle_note_save'));
        add_action('admin_post_mc_bewerbung_edit_name', array($this, 'handle_name_edit'));
        add_action('admin_post_mc_bewerbung_settings', array($this, 'handle_settings_save'));
    }

    public function activate() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            minecraft_name varchar(32) NOT NULL,
            real_name varchar(190) DEFAULT '',
            discord_name varchar(100) DEFAULT '',
            edition varchar(20) NOT NULL,
            age varchar(10) NOT NULL,
            email varchar(190) NOT NULL,
            reason text NOT NULL,
            rules_accepted tinyint(1) DEFAULT 0,
            status varchar(20) DEFAULT 'pending',
            webhook_result text DEFAULT '',
            webhook_success varchar(1) DEFAULT '',
            admin_note text DEFAULT '',
            decided_by varchar(100) DEFAULT '',
            decided_at datetime DEFAULT NULL,
            note_author varchar(100) DEFAULT '',
            note_updated_at datetime DEFAULT NULL,
            custom_answers longtext DEFAULT '',
            bedrock_uuid varchar(36) NOT NULL DEFAULT '',
            created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        MCB_Whitelist_Support::install_responses_table();

        $this->maybe_schedule_whitelist_cron();
    }

    public function deactivate() {
        wp_clear_scheduled_hook(self::WHITELIST_CRON_HOOK);
    }

    /**
     * Plant den täglichen Whitelist-Prüflauf ein, falls noch nicht geschehen.
     * Wird sowohl bei der Aktivierung als auch bei jedem "init" aufgerufen (siehe
     * Konstruktor) als Sicherheitsnetz für den Fall, dass activate() z. B. nach
     * einem reinen ZIP-Update nicht erneut ausgeführt wurde.
     */
    public function maybe_schedule_whitelist_cron() {
        if (!wp_next_scheduled(self::WHITELIST_CRON_HOOK)) {
            wp_schedule_event(time(), 'daily', self::WHITELIST_CRON_HOOK);
        }

        global $wpdb;
        $responses_table = MCB_Whitelist_Support::responses_table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $responses_table)) !== $responses_table) {
            MCB_Whitelist_Support::install_responses_table();
        }
    }

    private function table_exists() {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $this->table_name));

        if ($found !== $this->table_name) {
            return false;
        }

        // Sichere interne Prüfung: Falls eine ältere Tabelle existiert, wird nur die neue Webhook-Spalte ergänzt.
        // Diese Methode wird nicht als WordPress-Hook registriert.
        $columns = $wpdb->get_col("DESC {$this->table_name}", 0);
        if (is_array($columns) && !in_array('webhook_result', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD webhook_result text DEFAULT ''");
        }

        if (is_array($columns) && !in_array('real_name', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD real_name varchar(190) DEFAULT ''");
        }

        if (is_array($columns) && !in_array('webhook_success', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD webhook_success varchar(1) DEFAULT ''");
        }

        if (is_array($columns) && !in_array('discord_name', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD discord_name varchar(100) DEFAULT ''");
        }

        if (is_array($columns) && !in_array('admin_note', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD admin_note text DEFAULT ''");
        }

        if (is_array($columns) && !in_array('decided_by', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD decided_by varchar(100) NOT NULL DEFAULT ''");
        }

        if (is_array($columns) && !in_array('decided_at', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD decided_at datetime DEFAULT NULL");
        }

        if (is_array($columns) && !in_array('note_author', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD note_author varchar(100) NOT NULL DEFAULT ''");
        }

        if (is_array($columns) && !in_array('note_updated_at', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD note_updated_at datetime DEFAULT NULL");
        }

        if (is_array($columns) && !in_array('custom_answers', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD custom_answers longtext DEFAULT ''");
        }

        if (is_array($columns) && !in_array('bedrock_uuid', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->table_name} ADD bedrock_uuid varchar(36) NOT NULL DEFAULT ''");
        }

        return true;
    }

    private function get_settings() {
        return MCB_Whitelist_Support::get_settings();
    }

    private function status_label($status) {
        if ($status === 'accepted') {
            return 'Angenommen';
        }

        if ($status === 'rejected') {
            return 'Abgelehnt';
        }

        if ($status === 'removed') {
            return 'Von Whitelist entfernt';
        }

        return 'Ausstehend';
    }

    private function edition_label($edition) {
        return $edition === 'bedrock' ? 'Bedrock' : 'Java';
    }

    private function webhook_command($application, $action = 'add') {
        return MCB_Whitelist_Support::webhook_command($application, $action);
    }

    private function render_webhook_status_cell($row, $context = 'detail') {
        $webhook_attempted = in_array($row->status, array('accepted', 'removed'), true);
        $display_action = $row->status === 'removed' ? 'remove' : 'add';
        $command = $this->webhook_command($row, $display_action);
        $success = isset($row->webhook_success) ? $row->webhook_success : '';
        $hide_extra = $context === 'list' && $this->get_settings()['webhook_hide_message'] === '1';

        $html = $hide_extra ? '' : '<div style="font-size:12px;color:#646970;margin-bottom:5px;">Befehl: <code>' . esc_html($command) . '</code></div>';

        if (!$webhook_attempted) {
            $html .= '<span style="color:#8c8f94;font-size:12px;">Wird erst bei „Annehmen" gesendet</span>';
            return $html;
        }

        $badge_style = 'display:inline-block;padding:3px 10px;border-radius:12px;font-weight:700;font-size:12px;white-space:nowrap;';

        if ($success === '1') {
            $badge = '<span style="' . $badge_style . 'background:#dff5e3;border:1px solid #46b450;color:#0d4f1a;">✅ Erfolgreich</span>';
        } elseif ($success === '0') {
            $badge = '<span style="' . $badge_style . 'background:#f8d7da;border:1px solid #dc3232;color:#842029;">❌ Fehlgeschlagen</span>';
        } elseif ($success === 'w') {
            $badge = '<span style="' . $badge_style . 'background:#fcf0cf;border:1px solid #dba617;color:#7a5b00;">⚠️ Prüfen</span>';
        } else {
            $badge = '<span style="' . $badge_style . 'background:#f0f0f1;border:1px solid #c3c4c7;color:#50575e;">– Kein Webhook</span>';
        }

        $html .= $badge;

        if (!$hide_extra) {
            $settings = $this->get_settings();
            $raw_result = isset($row->webhook_result) ? $row->webhook_result : '';

            $override = '';
            if ($success === '1' && $settings['webhook_success_text'] !== '') {
                $override = $settings['webhook_success_text'];
            } elseif ($success === '0' && $settings['webhook_failed_text'] !== '') {
                $override = $settings['webhook_failed_text'];
            } elseif ($success === 'w' && $settings['webhook_warning_text'] !== '') {
                $override = $settings['webhook_warning_text'];
            }

            $display_text = $override !== '' ? $override : $raw_result;

            if ($display_text !== '') {
                // Bei eigenem Text bleibt die Original-Serverantwort als Tooltip beim Drüberhovern erhalten.
                $tooltip = $raw_result !== '' ? $raw_result : $display_text;
                $html .= '<div style="margin-top:5px;font-size:12px;color:#50575e;max-width:320px;white-space:normal;word-break:break-word;" title="' . esc_attr($tooltip) . '">' . esc_html($display_text) . '</div>';
            }
        }

        return $html;
    }

    /**
     * Zeigt eine einzelne Bewerbung als eigene, mobil-freundliche Seite mit allen Infos
     * (statt der breiten Tabelle, die auf dem Handy schlecht lesbar ist).
     */
    private function render_detail_page($row) {
        $current_url = admin_url('admin.php?page=minecraft-bewerbungen&view=' . $row->id);
        $list_url = admin_url('admin.php?page=minecraft-bewerbungen');
        ?>
        <div class="wrap">
            <p style="margin-bottom:16px;"><a href="<?php echo esc_url($list_url); ?>">&larr; Zurück zur Übersicht</a></p>

            <?php if (isset($_GET['note_saved'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Notiz gespeichert.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['name_saved'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Ingame-Name gespeichert.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['name_error'])) : ?>
                <div class="notice notice-error is-dismissible"><p>Ungültiger Ingame-Name (<?php echo esc_html($this->edition_label($row->edition)); ?>, erlaubte Zeichen/Länge beachten). Bitte erneut versuchen.</p></div>
            <?php endif; ?>

            <div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;">
                <h1 id="mc-name-display" style="margin-bottom:2px;text-transform:none;"><?php echo esc_html($row->minecraft_name); ?></h1>
                <button type="button" class="button button-small" onclick="document.getElementById('mc-name-display').style.display='none';this.style.display='none';document.getElementById('mc-name-edit-form').style.display='inline-flex';document.getElementById('mc-name-edit-input').focus();">✏️ Namen korrigieren</button>
            </div>
            <form id="mc-name-edit-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;align-items:center;gap:8px;margin-bottom:6px;">
                <?php wp_nonce_field('mc_edit_name_' . $row->id, 'mc_name_nonce'); ?>
                <input type="hidden" name="action" value="mc_bewerbung_edit_name">
                <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                <input type="hidden" name="return_to" value="<?php echo esc_attr($current_url); ?>">
                <input id="mc-name-edit-input" type="text" name="minecraft_name" value="<?php echo esc_attr($row->minecraft_name); ?>" style="font-size:16px;padding:4px 8px;" required>
                <button type="submit" class="button button-primary button-small">Speichern</button>
                <button type="button" class="button button-small" onclick="document.getElementById('mc-name-edit-form').style.display='none';document.getElementById('mc-name-display').style.display='inline';document.querySelector('#mc-name-display').nextElementSibling.style.display='inline-block';">Abbrechen</button>
            </form>
            <p style="margin-top:0;color:#646970;">
                Bewerbung #<?php echo esc_html($row->id); ?> · <?php echo esc_html($this->edition_label($row->edition)); ?> ·
                <strong><?php echo esc_html($this->status_label($row->status)); ?></strong>
            </p>

            <div style="max-width:640px;background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:20px;margin-bottom:20px;">
                <table style="width:100%;border-collapse:collapse;">
                    <tbody>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;width:150px;vertical-align:top;border-bottom:1px solid #f0f0f1;">Minecraft-Name</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html($row->minecraft_name); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Echter Name</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html(isset($row->real_name) && $row->real_name !== '' ? $row->real_name : '-'); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Discord-Name</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html(isset($row->discord_name) && $row->discord_name !== '' ? $row->discord_name : '-'); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Edition</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html($this->edition_label($row->edition)); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Alter</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html($row->age); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">E-Mail</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html($row->email !== '' ? $row->email : '-'); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Bewerbungsdatum</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html($row->created_at); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Status</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><strong><?php echo esc_html($this->status_label($row->status)); ?></strong></td>
                        </tr>
                        <?php if (!empty($row->decided_by)) : ?>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;border-bottom:1px solid #f0f0f1;">Entschieden von</th>
                            <td style="padding:10px 0;border-bottom:1px solid #f0f0f1;"><?php echo esc_html($row->decided_by); ?><?php echo !empty($row->decided_at) ? ' am ' . esc_html($row->decided_at) : ''; ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <th style="text-align:left;padding:10px 10px 10px 0;vertical-align:top;">Whitelist/Webhook</th>
                            <td style="padding:10px 0;"><?php echo $this->render_webhook_status_cell($row); ?></td>
                        </tr>
                    </tbody>
                </table>

                <?php $custom_answers = $this->decode_custom_answers(isset($row->custom_answers) ? $row->custom_answers : ''); ?>
                <?php foreach ($custom_answers as $entry) : ?>
                <h3 style="margin:16px 0 8px;"><?php echo esc_html($entry['question']); ?></h3>
                <p style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f6f7f7;padding:14px;border-radius:4px;margin:0;"><?php echo nl2br(esc_html($entry['answer'] !== '' ? $entry['answer'] : '–')); ?></p>
                <?php endforeach; ?>
            </div>

            <div style="max-width:640px;">
                <?php if ($row->status === 'pending') : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:12px;">
                        <?php wp_nonce_field('mc_status_' . $row->id, 'mc_status_nonce'); ?>
                        <input type="hidden" name="action" value="mc_bewerbung_status">
                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                        <input type="hidden" name="new_status" value="accepted">
                        <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                        <button class="button button-primary button-hero" type="submit" style="width:100%;">✅ Annehmen + E-Mail</button>
                    </form>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:12px;">
                        <?php wp_nonce_field('mc_status_' . $row->id, 'mc_status_nonce'); ?>
                        <input type="hidden" name="action" value="mc_bewerbung_status">
                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                        <input type="hidden" name="new_status" value="rejected">
                        <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                        <button class="button button-hero" type="submit" style="width:100%;">❌ Ablehnen + E-Mail</button>
                    </form>
                <?php elseif ($row->status === 'accepted' && isset($row->webhook_success) && $row->webhook_success !== '1') : ?>
                    <p>Diese Bewerbung wurde angenommen, aber der Spieler wurde noch nicht erfolgreich zur Whitelist hinzugefügt (siehe Whitelist/Webhook oben). Ingame-Namen ggf. oben korrigieren und danach erneut senden.</p>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:8px;">
                        <?php wp_nonce_field('mc_retry_' . $row->id, 'mc_retry_nonce'); ?>
                        <input type="hidden" name="action" value="mc_bewerbung_retry_whitelist">
                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                        <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                        <button class="button button-primary button-hero" type="submit" style="width:100%;">🔁 Zur Whitelist hinzufügen</button>
                    </form>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:8px;">
                        <?php wp_nonce_field('mc_check_' . $row->id, 'mc_check_nonce'); ?>
                        <input type="hidden" name="action" value="mc_bewerbung_check_whitelist">
                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                        <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                        <button class="button" type="submit" style="width:100%;">🔎 Whitelist-Status prüfen</button>
                    </form>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:12px;" onsubmit="return confirm('Wurde der Spieler bereits direkt am Server-Panel (ohne diesen Webhook) whitelistet? Der Status wird dann ohne erneuten Webhook-Aufruf als erfolgreich markiert.');">
                        <?php wp_nonce_field('mc_manual_' . $row->id, 'mc_manual_nonce'); ?>
                        <input type="hidden" name="action" value="mc_bewerbung_mark_manual">
                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                        <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                        <button class="button" type="submit" style="width:100%;">✅ Bereits manuell whitelistet</button>
                    </form>
                <?php elseif ($row->status === 'accepted') : ?>
                    <p>Diese Bewerbung wurde angenommen und der Spieler zur Whitelist gesendet.</p>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:12px;" onsubmit="return confirm('Spieler wirklich von der Whitelist entfernen? Der Befehl &quot;<?php echo esc_js($this->webhook_command($row, 'remove')); ?>&quot; wird an den Root-Server gesendet.');">
                        <?php wp_nonce_field('mc_remove_' . $row->id, 'mc_remove_nonce'); ?>
                        <input type="hidden" name="action" value="mc_bewerbung_remove">
                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                        <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                        <button class="button button-hero" type="submit" style="width:100%;">🗑️ Von Whitelist entfernen</button>
                    </form>
                <?php elseif ($row->status === 'removed') : ?>
                    <p>Dieser Spieler wurde von der Whitelist entfernt.</p>
                <?php else : ?>
                    <p>Diese Bewerbung wurde abgelehnt.</p>
                <?php endif; ?>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Möchtest du diese Bewerbung wirklich dauerhaft löschen? Diese Aktion kann nicht rückgängig gemacht werden.');">
                    <?php wp_nonce_field('mc_delete_' . $row->id, 'mc_delete_nonce'); ?>
                    <input type="hidden" name="action" value="mc_bewerbung_delete">
                    <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                    <button class="button button-link-delete" type="submit" style="width:100%;">Löschen</button>
                </form>
            </div>

            <div style="max-width:640px;background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:20px;margin-top:20px;">
                <h3 style="margin-top:0;margin-bottom:8px;">Interne Notiz</h3>
                <p class="description" style="margin-top:0;">Nur im Backend sichtbar – wird nie in E-Mails, Discord-Nachrichten oder an den Webhook gesendet.</p>
                <?php if (!empty($row->note_author)) : ?>
                    <p class="description" style="margin-top:0;">Zuletzt bearbeitet von <strong><?php echo esc_html($row->note_author); ?></strong><?php echo !empty($row->note_updated_at) ? ' am ' . esc_html($row->note_updated_at) : ''; ?>.</p>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('mc_note_' . $row->id, 'mc_note_nonce'); ?>
                    <input type="hidden" name="action" value="mc_bewerbung_note">
                    <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                    <input type="hidden" name="return_to" value="<?php echo esc_url($current_url); ?>">
                    <textarea name="admin_note" rows="4" style="width:100%;" placeholder="z. B. interne Anmerkungen, Historie, Warnungen ..."><?php echo esc_textarea(isset($row->admin_note) ? $row->admin_note : ''); ?></textarea>
                    <p style="margin-bottom:0;"><button class="button" type="submit">Notiz speichern</button></p>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Prüft eine per POST übergebene Rücksprung-URL (return_to) und lässt nur URLs zu,
     * die tatsächlich auf eine Seite dieses Plugins im WP-Backend zeigen. So kann nach
     * "Annehmen"/"Ablehnen" wahlweise zur Detailseite oder zur Liste zurückgesprungen werden,
     * ohne dass beliebige externe Redirect-Ziele möglich sind.
     */
    private function sanitize_return_url($raw, $fallback) {
        if (empty($raw)) {
            return $fallback;
        }

        $raw = esc_url_raw(wp_unslash($raw));
        $admin_base = admin_url('admin.php');

        if (strpos($raw, $admin_base) !== 0 || strpos($raw, 'page=minecraft-bewerbungen') === false) {
            return $fallback;
        }

        return $raw;
    }

    private function valid_minecraft_name($name, $edition) {
        $name = trim($name);

        if ($edition === 'bedrock') {
            return preg_match('/^[a-zA-Z0-9_\. ]{3,32}$/', $name) === 1;
        }

        return preg_match('/^[a-zA-Z0-9_]{3,16}$/', $name) === 1;
    }

    /**
     * Berechnet das Alter (in vollen Jahren) aus einem Geburtsdatum im Format
     * YYYY-MM-DD. Gibt null zurück, wenn das Datum ungültig, leer oder in der
     * Zukunft liegt.
     */
    private function calculate_age_from_birthdate($date_str) {
        if ($date_str === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_str)) {
            return null;
        }

        $birth = DateTime::createFromFormat('Y-m-d', $date_str);
        if (!$birth || $birth->format('Y-m-d') !== $date_str) {
            return null;
        }

        $today = new DateTime('today');
        if ($birth > $today) {
            return null;
        }

        return (int) $birth->diff($today)->y;
    }

    private function clean_page_url($url) {
        return remove_query_arg(array('mc_success', 'mc_error'), $url);
    }

    private function notice_text($code) {
        $settings = $this->get_settings();

        $messages = array(
            'success' => 'Vielen Dank für deine Bewerbung! Wir prüfen sie und melden uns bei dir.',
            'table' => 'Die Datenbanktabelle fehlt. Bitte deaktiviere und aktiviere das Plugin einmal neu.',
            'nonce' => 'Sicherheitsprüfung fehlgeschlagen. Bitte lade die Seite neu.',
            'real_name' => 'Bitte gib deinen echten Namen an.',
            'name' => 'Der Minecraft-Name ist ungültig.',
            'edition' => 'Bitte wähle Java oder Bedrock aus.',
            'age' => $settings['age_input_mode'] === 'age' ? 'Bitte gib ein gültiges Alter an.' : 'Bitte gib ein gültiges Geburtsdatum an.',
            'age_min' => 'Du musst mindestens 16 Jahre alt sein, um dich zu bewerben.',
            'email' => 'Die E-Mail-Adresse ist ungültig. Lasse das Feld leer oder gib eine gültige Adresse ein.',
            'email_required' => 'Bitte gib eine gültige E-Mail-Adresse an.',
            'custom_questions' => 'Bitte fülle alle als Pflichtfeld markierten Zusatzfragen aus.',
            'rules' => 'Bitte bestätige, dass du die Regeln gelesen hast.',
            'save' => 'Die Bewerbung konnte nicht gespeichert werden.',
            'duplicate' => 'Es liegt bereits eine offene Bewerbung mit diesem Minecraft-Namen vor. Bitte warte, bis diese bearbeitet wurde.',
        );

        return isset($messages[$code]) ? $messages[$code] : 'Bitte prüfe deine Eingaben.';
    }

    /**
     * Liest die in den Einstellungen selbst definierten Zusatzfragen aus.
     * Nur Fragen mit ausgefülltem Text werden zurückgegeben (Index => Fragetext);
     * eine leere Frage taucht weder im Formular noch in Anzeigen auf.
     */
    private function custom_questions($settings = null) {
        if ($settings === null) {
            $settings = $this->get_settings();
        }

        $questions = array();
        for ($i = 1; $i <= 5; $i++) {
            $label = isset($settings['custom_question_' . $i]) ? trim($settings['custom_question_' . $i]) : '';
            if ($label !== '') {
                $questions[$i] = array(
                    'label' => $label,
                    'required' => isset($settings['custom_question_' . $i . '_required']) && $settings['custom_question_' . $i . '_required'] === '1',
                );
            }
        }

        return $questions;
    }

    /**
     * Formatiert die gespeicherten Zusatzfragen/-antworten (Array von
     * ['question' => ..., 'answer' => ...]) als lesbaren Text für Platzhalter
     * wie {custom_answers} in E-Mail-/Discord-Vorlagen.
     */
    private function format_custom_answers($custom_answers) {
        if (empty($custom_answers) || !is_array($custom_answers)) {
            return '';
        }

        $lines = array();
        foreach ($custom_answers as $entry) {
            if (empty($entry['question'])) {
                continue;
            }
            $answer = isset($entry['answer']) && $entry['answer'] !== '' ? $entry['answer'] : '(keine Angabe)';
            $lines[] = $entry['question'] . ': ' . $answer;
        }

        return implode("\n", $lines);
    }

    private function decode_custom_answers($raw) {
        return MCB_Whitelist_Support::decode_custom_answers($raw);
    }

    private function styles() {
        return '<style>
            .mc-app-wrap,.mc-app-wrap *{box-sizing:border-box}
            .mc-app-box{max-width:820px;margin:28px auto;padding:30px;border-radius:18px;background:var(--nbo-card);border:1px solid color-mix(in srgb, var(--nbo-primary) 55%, transparent);box-shadow:0 18px 45px rgba(0,0,0,.35),inset 0 0 0 1px rgba(255,255,255,.04);color:var(--nbo-text)}
            .mc-app-box h2{margin:0 0 8px;color:var(--nbo-text);font-size:clamp(26px,4vw,38px);line-height:1.1}
            .mc-app-intro{margin:0 0 24px;color:color-mix(in srgb, var(--nbo-text) 85%, transparent);font-size:16px}
            .mc-app-field{margin-bottom:18px}
            .mc-app-field label{display:block;font-weight:800;margin-bottom:8px;color:var(--nbo-text)}
            .mc-app-field input:not([type=checkbox]),.mc-app-field select,.mc-app-field textarea{display:block;width:100%;min-height:46px;border:1px solid color-mix(in srgb, var(--nbo-primary) 85%, transparent);border-radius:12px;padding:13px 14px;font-size:16px;background:var(--nbo-bg)!important;color:var(--nbo-text)!important;outline:none;-webkit-text-fill-color:var(--nbo-text)}
            .mc-app-field textarea{min-height:150px;resize:vertical}
            .mc-app-help{font-size:13px;color:color-mix(in srgb, var(--nbo-text) 70%, transparent);margin-top:6px}
            .mc-app-checkbox{display:flex!important;align-items:center;gap:9px;color:var(--nbo-text)}
            .mc-app-checkbox input{width:18px;height:18px;min-width:18px;accent-color:var(--nbo-primary)}
            .mc-app-name-row{display:flex;align-items:center;gap:12px}
            .mc-app-name-row input{flex:1}
            .mc-app-skin-preview{width:46px;height:46px;border-radius:10px;border:1px solid color-mix(in srgb, var(--nbo-primary) 60%, transparent);background:var(--nbo-bg);image-rendering:pixelated;flex-shrink:0}
            .mc-app-edition-tiles{display:flex;gap:12px;flex-wrap:wrap}
            .mc-app-edition-tile{position:relative;flex:1;min-width:140px;display:flex!important;flex-direction:column;align-items:center;justify-content:center;gap:6px;padding:16px;min-height:0!important;border:1px solid color-mix(in srgb, var(--nbo-primary) 40%, transparent);border-radius:12px;cursor:pointer;background:var(--nbo-bg);color:var(--nbo-text);font-weight:700;text-align:center;transition:border-color .15s,background .15s}
            .mc-app-edition-tile input{position:absolute;opacity:0;width:1px;height:1px;pointer-events:none}
            .mc-app-edition-tile .mc-app-edition-icon{font-size:28px}
            .mc-app-edition-tile.is-selected,.mc-app-edition-tile:has(input:checked){border-color:var(--nbo-primary);background:color-mix(in srgb, var(--nbo-primary) 15%, var(--nbo-card))}
            .mc-app-edition-tile:focus-within{outline:2px solid var(--nbo-primary);outline-offset:2px}
            .mc-app-steps{display:flex;justify-content:space-between;margin-bottom:26px;gap:8px;flex-wrap:wrap}
            .mc-app-step-indicator{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:700;color:color-mix(in srgb, var(--nbo-text) 55%, transparent);flex:1;justify-content:center;cursor:pointer;background:none;border:0;padding:4px;font-family:inherit}
            .mc-app-step-num{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;min-width:26px;border-radius:50%;border:1px solid color-mix(in srgb, var(--nbo-text) 40%, transparent);font-size:13px}
            .mc-app-step-indicator.is-active{color:var(--nbo-text)}
            .mc-app-step-indicator.is-active .mc-app-step-num{border-color:var(--nbo-primary);color:var(--nbo-primary)}
            .mc-app-step-indicator.is-done .mc-app-step-num{background:var(--nbo-primary);border-color:var(--nbo-primary);color:var(--nbo-bg)}
            .mc-app-step-nav{display:flex;justify-content:space-between;margin-top:10px;gap:12px}
            .mc-app-button-secondary{background:color-mix(in srgb, var(--nbo-primary) 15%, var(--nbo-card))!important;color:var(--nbo-text)!important}
            .mc-app-button-secondary:hover{background:color-mix(in srgb, var(--nbo-primary) 25%, var(--nbo-card))!important}
            @media(max-width:700px){.mc-app-step-indicator span:last-child{display:none}.mc-app-step-nav .mc-app-button{flex:1}}
            .mc-app-wrap [hidden]{display:none!important}
            .mc-app-button{display:inline-block;border:0;border-radius:12px;padding:13px 24px;font-size:16px;font-weight:900;cursor:pointer;background:linear-gradient(180deg,var(--nbo-primary),color-mix(in srgb, var(--nbo-primary) 70%, black));color:var(--nbo-bg)!important;text-transform:uppercase;letter-spacing:.4px;box-shadow:0 8px 18px rgba(0,0,0,.28)}
            .mc-app-button:hover{background:linear-gradient(180deg,color-mix(in srgb, var(--nbo-primary) 85%, white),var(--nbo-primary))}
            .mc-app-notice{max-width:820px;margin:18px auto;padding:15px 17px;border-radius:12px;font-weight:800}
            .mc-app-success{background:#dff5e3;border:1px solid #46b450;color:#0d4f1a}
            .mc-app-error{background:#f8d7da;border:1px solid #dc3232;color:#842029}
            @media(max-width:700px){.mc-app-box{padding:22px;margin:20px 0}.mc-app-button{width:100%}}
        </style>';
    }

    public function render_form() {
        $settings = $this->get_settings();
        $email_field_enabled = $settings['email_field_enabled'] === '1';
        $email_required = $settings['email_required'] === '1';
        $real_name_required = $settings['real_name_required'] === '1';
        $custom_questions = $this->custom_questions($settings);

        $current_url = (is_ssl() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
        $return_url = esc_url_raw($this->clean_page_url($current_url));

        ob_start();

        echo $this->styles();
        echo '<div class="mc-app-wrap">';

        if (isset($_GET['mc_success'])) {
            echo '<div class="mc-app-notice mc-app-success">' . esc_html($this->notice_text('success')) . '</div>';
        }

        if (isset($_GET['mc_error'])) {
            $code = sanitize_text_field(wp_unslash($_GET['mc_error']));
            echo '<div class="mc-app-notice mc-app-error">' . esc_html($this->notice_text($code)) . '</div>';
        }

        ?>
        <div class="mc-app-box">
           <center> Fülle das Formular vollständig aus. Wir prüfen deine Bewerbung und melden uns per E-Mail.</center>
  </p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('mc_bewerbung_submit', 'mc_nonce'); ?>
                <input type="hidden" name="action" value="mc_bewerbung_submit">
                <input type="hidden" name="return_url" value="<?php echo esc_attr($return_url); ?>">

                <div class="mc-app-steps">
                    <button type="button" class="mc-app-step-indicator is-active" data-step-indicator="0"><span class="mc-app-step-num">1</span><span>Persönliches</span></button>
                    <button type="button" class="mc-app-step-indicator" data-step-indicator="1"><span class="mc-app-step-num">2</span><span>Minecraft</span></button>
                    <button type="button" class="mc-app-step-indicator" data-step-indicator="2"><span class="mc-app-step-num">3</span><span>Bewerbung</span></button>
                </div>

                <div class="mc-app-step" data-step="0">
                    <div class="mc-app-field">
                        <label for="mc_real_name">Echter Name<?php echo $real_name_required ? ' *' : ''; ?></label>
                        <input id="mc_real_name" name="real_name" type="text" <?php echo $real_name_required ? 'required' : ''; ?>>
                    </div>

                    <?php if ($settings['age_input_mode'] === 'age') : ?>
                    <div class="mc-app-field">
                        <label for="mc_age">Alter *</label>
                        <input id="mc_age" name="age" type="number" min="1" max="120" required>
                        <div class="mc-app-help">Du musst mindestens 16 Jahre alt sein, um dich zu bewerben.</div>
                    </div>
                    <?php else : ?>
                    <div class="mc-app-field">
                        <label for="mc_birthdate">Geburtsdatum *</label>
                        <input id="mc_birthdate" name="birthdate" type="date" max="<?php echo esc_attr(date('Y-m-d')); ?>" required>
                        <div class="mc-app-help">Du musst mindestens 16 Jahre alt sein, um dich zu bewerben.</div>
                    </div>
                    <?php endif; ?>

                    <?php if ($email_field_enabled) : ?>
                    <div class="mc-app-field">
                        <label for="mc_email">E-Mail-Adresse<?php echo $email_required ? ' *' : ''; ?></label>
                        <input id="mc_email" name="email" type="email" <?php echo $email_required ? 'required' : ''; ?>>
                        <div class="mc-app-help"><?php echo $email_required
                            ? 'Wir senden Dir eine E-Mail bei Annahme oder Ablehnung.'
                            : 'Wenn du eine E-Mail angibst, senden wir dir die Annahme oder Ablehnung.'; ?></div>
                    </div>
                    <?php endif; ?>

                    <div class="mc-app-field">
                        <label for="mc_discord_name">Discord-Name</label>
                        <input id="mc_discord_name" name="discord_name" type="text" maxlength="100">
                    </div>
                </div>

                <div class="mc-app-step" data-step="1" hidden>
                    <div class="mc-app-field">
                        <label>Edition *</label>
                        <div class="mc-app-edition-tiles">
                            <label class="mc-app-edition-tile">
                                <input type="radio" name="edition" value="java" required>
                                <span class="mc-app-edition-icon">💻</span>
                                <span>Java-Edition</span>
                            </label>
                            <label class="mc-app-edition-tile">
                                <input type="radio" name="edition" value="bedrock" required>
                                <span class="mc-app-edition-icon">📱</span>
                                <span>Bedrock-Edition</span>
                            </label>
                        </div>
                        <div class="mc-app-help">Für Smartphone, Xbox oder PlayStation wähle Bedrock-Edition. Wir benötigen deinen Minecraft-Spielernamen, nicht deinen Mojang-Accountnamen.</div>
                    </div>

                    <div class="mc-app-field">
                        <label for="mc_minecraft_name">Minecraft-Name *</label>
                        <div class="mc-app-name-row">
                            <input id="mc_minecraft_name" name="minecraft_name" type="text" required autocomplete="off">
                            <img id="mc_skin_preview" class="mc-app-skin-preview" src="" alt="" hidden>
                        </div>
                        <div class="mc-app-help">Skin-Vorschau funktioniert nur für Java-Namen.</div>
                    </div>
                </div>

                <div class="mc-app-step" data-step="2" hidden>
                    <?php foreach ($custom_questions as $q_index => $q) : ?>
                    <div class="mc-app-field">
                        <label for="mc_custom_answer_<?php echo (int) $q_index; ?>"><?php echo esc_html($q['label']); ?><?php echo $q['required'] ? ' *' : ''; ?></label>
                        <textarea id="mc_custom_answer_<?php echo (int) $q_index; ?>" name="custom_answer_<?php echo (int) $q_index; ?>" <?php echo $q['required'] ? 'required' : ''; ?>></textarea>
                    </div>
                    <?php endforeach; ?>

                    <div class="mc-app-field">
                        <label class="mc-app-checkbox">
                            <input name="rules_accepted" type="checkbox" value="1" required>
                            <span>Ich habe die <a href="https://newblockorder.de/regeln" target="_blank">Regeln</a> gelesen und akzeptiere sie. *</span>
                        </label>
                    </div>
                </div>

                <div class="mc-app-step-nav">
                    <button type="button" class="mc-app-button mc-app-button-secondary" data-step-back hidden>← Zurück</button>
                    <button type="button" class="mc-app-button" data-step-next style="margin-left:auto;">Weiter →</button>
                    <button class="mc-app-button" type="submit" data-step-submit hidden>Bewerbung absenden</button>
                </div>
            </form>
        </div>
        <script>
        (function(){
            var nameInput = document.getElementById('mc_minecraft_name');
            var preview = document.getElementById('mc_skin_preview');
            var editionRadios = document.querySelectorAll('.mc-app-edition-tile input[name="edition"]');

            function currentEdition() {
                for (var i = 0; i < editionRadios.length; i++) {
                    if (editionRadios[i].checked) { return editionRadios[i].value; }
                }
                return '';
            }

            if (nameInput && preview) {
                var timer = null;

                function updatePreview() {
                    var name = nameInput.value.trim();
                    if (name.length < 3 || currentEdition() === 'bedrock') {
                        preview.hidden = true;
                        preview.src = '';
                        return;
                    }
                    preview.src = 'https://minotar.net/helm/' + encodeURIComponent(name) + '/64.png';
                    preview.alt = 'Skin-Vorschau von ' + name;
                    preview.hidden = false;
                }

                nameInput.addEventListener('input', function(){
                    clearTimeout(timer);
                    timer = setTimeout(updatePreview, 400);
                });

                editionRadios.forEach(function(radio){
                    radio.addEventListener('change', updatePreview);
                });

                updatePreview();
            }

            editionRadios.forEach(function(radio){
                radio.addEventListener('change', function(){
                    editionRadios.forEach(function(r){
                        r.closest('.mc-app-edition-tile').classList.toggle('is-selected', r.checked);
                    });
                });
            });
        })();
        (function(){
            var steps = document.querySelectorAll('.mc-app-step');
            var indicators = document.querySelectorAll('.mc-app-step-indicator');
            var backBtn = document.querySelector('[data-step-back]');
            var nextBtn = document.querySelector('[data-step-next]');
            var submitBtn = document.querySelector('[data-step-submit]');
            if (!steps.length || !backBtn || !nextBtn || !submitBtn) { return; }

            var current = 0;

            function showStep(index) {
                current = index;
                steps.forEach(function(step, i){ step.hidden = i !== index; });
                indicators.forEach(function(ind, i){
                    ind.classList.toggle('is-active', i === index);
                    ind.classList.toggle('is-done', i < index);
                });
                var isLast = index === steps.length - 1;
                backBtn.hidden = index === 0;
                nextBtn.hidden = isLast;
                submitBtn.hidden = !isLast;
                steps[index].scrollIntoView({block: 'nearest'});
            }

            function stepValid(index) {
                var inputs = steps[index].querySelectorAll('input, select, textarea');
                for (var i = 0; i < inputs.length; i++) {
                    if (!inputs[i].checkValidity()) {
                        inputs[i].reportValidity();
                        return false;
                    }
                }
                return true;
            }

            nextBtn.addEventListener('click', function(){
                if (stepValid(current) && current < steps.length - 1) {
                    showStep(current + 1);
                }
            });

            backBtn.addEventListener('click', function(){
                if (current > 0) { showStep(current - 1); }
            });

            indicators.forEach(function(ind, i){
                ind.addEventListener('click', function(){
                    var target = parseInt(this.getAttribute('data-step-indicator'), 10);
                    if (target <= current) { showStep(target); return; }
                    for (var s = current; s < target; s++) {
                        if (!stepValid(s)) { showStep(s); return; }
                    }
                    showStep(target);
                });
            });

            showStep(0);
        })();
        </script>
        <?php

        echo '</div>';
        return ob_get_clean();
    }

    private function send_new_application_notification($application_data) {
        $settings = $this->get_settings();

        if ($settings['admin_notify_enabled'] !== '1') {
            return false;
        }

        if (empty($settings['admin_notify_email']) || !is_email($settings['admin_notify_email'])) {
            return false;
        }

        $replacements = array(
            '{real_name}' => isset($application_data['real_name']) ? $application_data['real_name'] : '',
            '{minecraft_name}' => isset($application_data['minecraft_name']) ? $application_data['minecraft_name'] : '',
            '{discord_name}' => !empty($application_data['discord_name']) ? $application_data['discord_name'] : '-',
            '{edition}' => isset($application_data['edition']) ? $this->edition_label($application_data['edition']) : '',
            '{age}' => isset($application_data['age']) ? $application_data['age'] : '',
            '{email}' => isset($application_data['email']) && $application_data['email'] !== '' ? $application_data['email'] : '-',
            '{custom_answers}' => isset($application_data['custom_answers']) ? $this->format_custom_answers($application_data['custom_answers']) : '',
        );

        $subject = strtr($settings['admin_notify_subject'], $replacements);
        $message = strtr($settings['admin_notify_message'], $replacements);

        $headers = array('Content-Type: text/plain; charset=UTF-8');

        if (!empty($settings['from_name']) && !empty($settings['from_email']) && is_email($settings['from_email'])) {
            $headers[] = 'From: ' . sanitize_text_field($settings['from_name']) . ' <' . sanitize_email($settings['from_email']) . '>';
        } elseif (!empty($settings['from_name'])) {
            $headers[] = 'From: ' . sanitize_text_field($settings['from_name']) . ' <' . get_option('admin_email') . '>';
        }

        return wp_mail($settings['admin_notify_email'], $subject, $message, $headers);
    }

    private function send_discord_notification($application_data) {
        $settings = $this->get_settings();

        if ($settings['discord_notify_enabled'] !== '1' || empty($settings['discord_webhook_url'])) {
            return false;
        }

        $replacements = array(
            '{real_name}' => isset($application_data['real_name']) ? $application_data['real_name'] : '',
            '{minecraft_name}' => isset($application_data['minecraft_name']) ? $application_data['minecraft_name'] : '',
            '{discord_name}' => !empty($application_data['discord_name']) ? $application_data['discord_name'] : '-',
            '{edition}' => isset($application_data['edition']) ? $this->edition_label($application_data['edition']) : '',
            '{age}' => isset($application_data['age']) ? $application_data['age'] : '',
            '{email}' => isset($application_data['email']) && $application_data['email'] !== '' ? $application_data['email'] : '-',
            '{custom_answers}' => isset($application_data['custom_answers']) ? $this->format_custom_answers($application_data['custom_answers']) : '',
        );

        $content = strtr($settings['discord_message'], $replacements);

        $response = wp_remote_post($settings['discord_webhook_url'], array(
            'timeout' => 10,
            'headers' => array('Content-Type' => 'application/json'),
            'body' => wp_json_encode(array(
                'content' => $content,
                'username' => 'Minecraft Bewerbungen',
            )),
        ));

        if (is_wp_error($response)) {
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        return $code >= 200 && $code < 300;
    }

    public function handle_form_submit() {
        $return_url = isset($_POST['return_url']) ? esc_url_raw(wp_unslash($_POST['return_url'])) : home_url('/');
        $return_url = $this->clean_page_url($return_url);

        if (!$this->table_exists()) {
            wp_safe_redirect(add_query_arg('mc_error', 'table', $return_url));
            exit;
        }

        if (!isset($_POST['mc_nonce']) || !wp_verify_nonce($_POST['mc_nonce'], 'mc_bewerbung_submit')) {
            wp_safe_redirect(add_query_arg('mc_error', 'nonce', $return_url));
            exit;
        }

        $settings = $this->get_settings();
        $email_field_enabled = $settings['email_field_enabled'] === '1';
        $email_required = $settings['email_required'] === '1';
        $real_name_required = $settings['real_name_required'] === '1';
        $prevent_duplicate_pending = $settings['prevent_duplicate_pending'] === '1';

        $real_name = isset($_POST['real_name']) ? trim(sanitize_text_field(wp_unslash($_POST['real_name']))) : '';
        $minecraft_name = isset($_POST['minecraft_name']) ? trim(sanitize_text_field(wp_unslash($_POST['minecraft_name']))) : '';
        $edition = isset($_POST['edition']) ? strtolower(trim(sanitize_text_field(wp_unslash($_POST['edition'])))) : '';
        $birthdate = isset($_POST['birthdate']) ? trim(sanitize_text_field(wp_unslash($_POST['birthdate']))) : '';
        $email = ($email_field_enabled && isset($_POST['email'])) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $discord_name = isset($_POST['discord_name']) ? trim(sanitize_text_field(wp_unslash($_POST['discord_name']))) : '';
        $discord_name = mb_substr($discord_name, 0, 100);
        $rules_accepted = isset($_POST['rules_accepted']) ? 1 : 0;

        $custom_questions = $this->custom_questions($settings);
        $custom_answers = array();
        $custom_questions_valid = true;
        foreach ($custom_questions as $q_index => $q) {
            $field = 'custom_answer_' . $q_index;
            $answer = isset($_POST[$field]) ? trim(sanitize_textarea_field(wp_unslash($_POST[$field]))) : '';
            if ($q['required'] && $answer === '') {
                $custom_questions_valid = false;
            }
            $custom_answers[] = array('question' => $q['label'], 'answer' => $answer);
        }

        if ($real_name_required) {
            if ($real_name === '' || mb_strlen($real_name) < 2) {
                wp_safe_redirect(add_query_arg('mc_error', 'real_name', $return_url));
                exit;
            }
        } elseif ($real_name !== '' && mb_strlen($real_name) < 2) {
            wp_safe_redirect(add_query_arg('mc_error', 'real_name', $return_url));
            exit;
        }

        if (!in_array($edition, array('java', 'bedrock'), true)) {
            wp_safe_redirect(add_query_arg('mc_error', 'edition', $return_url));
            exit;
        }

        if (!$this->valid_minecraft_name($minecraft_name, $edition)) {
            wp_safe_redirect(add_query_arg('mc_error', 'name', $return_url));
            exit;
        }

        if ($settings['age_input_mode'] === 'age') {
            $age_raw = isset($_POST['age']) ? trim(sanitize_text_field(wp_unslash($_POST['age']))) : '';
            $age_int = ($age_raw !== '' && is_numeric($age_raw)) ? intval($age_raw) : null;
        } else {
            $age_int = $this->calculate_age_from_birthdate($birthdate);
        }
        if ($age_int === null || $age_int > 120) {
            wp_safe_redirect(add_query_arg('mc_error', 'age', $return_url));
            exit;
        }
        if ($age_int < 16) {
            wp_safe_redirect(add_query_arg('mc_error', 'age_min', $return_url));
            exit;
        }

        if (!empty($email) && !is_email($email)) {
            wp_safe_redirect(add_query_arg('mc_error', 'email', $return_url));
            exit;
        }

        if ($email_field_enabled && $email_required && empty($email)) {
            wp_safe_redirect(add_query_arg('mc_error', 'email_required', $return_url));
            exit;
        }

        if (!$custom_questions_valid) {
            wp_safe_redirect(add_query_arg('mc_error', 'custom_questions', $return_url));
            exit;
        }

        if (!$rules_accepted) {
            wp_safe_redirect(add_query_arg('mc_error', 'rules', $return_url));
            exit;
        }

        global $wpdb;

        if ($prevent_duplicate_pending) {
            $existing_pending = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->table_name} WHERE minecraft_name = %s AND edition = %s AND status = 'pending'",
                $minecraft_name, $edition
            ));

            if ($existing_pending) {
                wp_safe_redirect(add_query_arg('mc_error', 'duplicate', $return_url));
                exit;
            }
        }

        $saved = $wpdb->insert(
            $this->table_name,
            array(
                'minecraft_name' => $minecraft_name,
                'real_name' => $real_name,
                'discord_name' => $discord_name,
                'edition' => $edition,
                'age' => (string) $age_int,
                'email' => $email,
                'reason' => '',
                'rules_accepted' => $rules_accepted,
                'custom_answers' => wp_json_encode($custom_answers),
                'status' => 'pending',
                'created_at' => current_time('mysql'),
            ),
            array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s')
        );

        if (!$saved) {
            wp_safe_redirect(add_query_arg('mc_error', 'save', $return_url));
            exit;
        }

        $notification_data = array(
            'real_name' => isset($real_name) ? $real_name : '',
            'minecraft_name' => $minecraft_name,
            'discord_name' => $discord_name,
            'edition' => $edition,
            'age' => (string) $age_int,
            'email' => $email,
            'custom_answers' => $custom_answers,
        );

        $this->send_new_application_notification($notification_data);
        $this->send_discord_notification($notification_data);

        wp_safe_redirect(add_query_arg('mc_success', '1', $return_url));
        exit;
    }

    public function add_admin_menu() {
        add_menu_page(
            'Minecraft Bewerbungen',
            'MC Bewerbungen',
            'manage_options',
            'minecraft-bewerbungen',
            array($this, 'render_admin_page'),
            'dashicons-groups',
            26
        );

        add_submenu_page(
            'minecraft-bewerbungen',
            'Einstellungen',
            'Einstellungen',
            'manage_options',
            'minecraft-bewerbungen-settings',
            array($this, 'render_settings_page')
        );

        add_submenu_page(
            'minecraft-bewerbungen',
            'Antwort-Protokoll',
            'Antwort-Protokoll',
            'manage_options',
            'minecraft-bewerbungen-responses',
            array($this, 'render_responses_page')
        );
    }

    /**
     * Übersicht aller bisher gesehenen, unterschiedlichen Whitelist-Rückmeldungen
     * (Webhook und Server-Log), normalisiert und dedupliziert mit Zähler - siehe
     * MCB_Whitelist_Support::log_response(). Dient als Nachschlagewerk, welche
     * Formulierungen der Root-Server tatsächlich verwendet, um die Erfolgs-/
     * Fehler-Erkennung gezielt auswerten und nachschärfen zu können.
     */
    public function render_responses_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        global $wpdb;
        $table = MCB_Whitelist_Support::responses_table();

        if (isset($_POST['mc_responses_clear']) && check_admin_referer('mc_responses_clear')) {
            $wpdb->query("TRUNCATE TABLE {$table}");
            echo '<div class="notice notice-success is-dismissible"><p>Protokoll geleert.</p></div>';
        }

        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
        $rows = $exists
            ? $wpdb->get_results("SELECT * FROM {$table} ORDER BY last_seen DESC")
            : array();

        $badge = function ($success) {
            if ($success === '1') return '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#dff5e3;border:1px solid #46b450;color:#0d4f1a;font-size:12px;">✅ Erfolgreich</span>';
            if ($success === '0') return '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#f8d7da;border:1px solid #dc3232;color:#842029;font-size:12px;">❌ Fehlgeschlagen</span>';
            if ($success === 'w') return '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#fcf0cf;border:1px solid #dba617;color:#7a5b00;font-size:12px;">⚠️ Unklar</span>';
            return '<span style="display:inline-block;padding:2px 8px;border-radius:10px;background:#f0f0f1;border:1px solid #c3c4c7;color:#50575e;font-size:12px;">– Keine</span>';
        };

        $success_label = function ($success) {
            if ($success === '1') return 'Erfolgreich';
            if ($success === '0') return 'Fehlgeschlagen';
            if ($success === 'w') return 'Unklar';
            return 'Keine';
        };

        // Klartext-Fassung der Tabelle für den "Alle kopieren"-Button - auf dem
        // Handy lässt sich die breite Tabelle schlecht lesen/markieren, dieser
        // Text ist zum Einfügen (z. B. in einen Chat) gedacht.
        $copy_lines = array();
        foreach ($rows as $row) {
            $copy_lines[] = implode("\n", array(
                'Muster: ' . $row->example_text,
                'Edition: ' . ($row->edition === 'bedrock' ? 'Bedrock' : 'Java')
                    . ' | Aktion: ' . $row->action
                    . ' | Quelle: ' . ($row->source === 'log' ? 'Server-Log' : 'Webhook')
                    . ' | Ergebnis: ' . $success_label($row->success)
                    . ' | Häufigkeit: ' . (int) $row->occurrences,
                'Zuerst gesehen: ' . $row->first_seen . ' | Zuletzt gesehen: ' . $row->last_seen,
            ));
        }
        $copy_text = implode("\n---\n", $copy_lines);
        ?>
        <div class="wrap">
            <h1>Antwort-Protokoll</h1>
            <p class="description" style="max-width:780px;">
                Hält jede unterschiedliche Rückmeldung fest, die das Plugin bisher von eurem Root-Server-Webhook bzw. aus der
                Server-Log-Datei bekommen hat (Spielername und Zeitstempel werden dabei durch Platzhalter ersetzt, damit
                gleiche Formulierungen zu einem Eintrag zusammengefasst werden). Damit lässt sich auf einen Blick sehen,
                welche Formulierungen euer Server tatsächlich verwendet und ob sie korrekt als Erfolg/Fehlschlag erkannt
                werden - hilfreich, um die Erkennung gezielt nachzuschärfen, statt auf Zuruf zu raten.
            </p>

            <?php if (empty($rows)) : ?>
                <p>Noch keine Rückmeldungen protokolliert.</p>
            <?php else : ?>
                <p>
                    <button type="button" class="button button-primary" id="mc-responses-copy-btn" onclick="mcCopyResponses()">📋 Alle kopieren</button>
                    <span id="mc-responses-copy-feedback" style="margin-left:8px;color:#0d4f1a;font-weight:600;"></span>
                </p>
                <textarea id="mc-responses-copy-text" style="position:absolute;left:-9999px;top:-9999px;" readonly><?php echo esc_textarea($copy_text); ?></textarea>
                <script>
                function mcCopyResponses() {
                    var textarea = document.getElementById('mc-responses-copy-text');
                    var feedback = document.getElementById('mc-responses-copy-feedback');
                    var text = textarea.value;

                    function showFeedback(ok) {
                        feedback.style.color = ok ? '#0d4f1a' : '#842029';
                        feedback.textContent = ok ? 'Kopiert! ✅' : 'Kopieren fehlgeschlagen – bitte Text manuell markieren.';
                        setTimeout(function () { feedback.textContent = ''; }, 4000);
                    }

                    function fallbackCopy() {
                        textarea.style.position = 'fixed';
                        textarea.focus();
                        textarea.select();
                        try {
                            var ok = document.execCommand('copy');
                            showFeedback(ok);
                        } catch (e) {
                            showFeedback(false);
                        }
                        textarea.style.position = 'absolute';
                    }

                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(text).then(function () {
                            showFeedback(true);
                        }, fallbackCopy);
                    } else {
                        fallbackCopy();
                    }
                }
                </script>
                <table class="widefat fixed striped">
                    <thead>
                        <tr>
                            <th>Muster</th>
                            <th>Edition</th>
                            <th>Aktion</th>
                            <th>Quelle</th>
                            <th>Ergebnis</th>
                            <th>Häufigkeit</th>
                            <th>Zuerst gesehen</th>
                            <th>Zuletzt gesehen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <tr>
                                <td style="white-space:normal;word-break:break-word;max-width:420px;"><code><?php echo esc_html($row->example_text); ?></code></td>
                                <td><?php echo esc_html($row->edition === 'bedrock' ? 'Bedrock' : 'Java'); ?></td>
                                <td><?php echo esc_html($row->action); ?></td>
                                <td><?php echo esc_html($row->source === 'log' ? 'Server-Log' : 'Webhook'); ?></td>
                                <td><?php echo $badge($row->success); ?></td>
                                <td><?php echo (int) $row->occurrences; ?></td>
                                <td><?php echo esc_html($row->first_seen); ?></td>
                                <td><?php echo esc_html($row->last_seen); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <form method="post" style="margin-top:16px;" onsubmit="return confirm('Protokoll wirklich vollständig leeren?');">
                    <?php wp_nonce_field('mc_responses_clear'); ?>
                    <button class="button" type="submit" name="mc_responses_clear" value="1">Protokoll leeren</button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        global $wpdb;

        $view_id = isset($_GET['view']) ? absint($_GET['view']) : 0;

        if ($view_id > 0) {
            $row = $this->table_exists()
                ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $view_id))
                : null;

            if ($row) {
                $this->render_detail_page($row);
                return;
            }

            ?>
            <div class="wrap">
                <h1>Minecraft Bewerbungen</h1>
                <div class="notice notice-error"><p>Diese Bewerbung wurde nicht gefunden (evtl. bereits gelöscht).</p></div>
                <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=minecraft-bewerbungen')); ?>">&larr; Zurück zur Übersicht</a></p>
            </div>
            <?php
            return;
        }

        $rows = array();
        $search = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
        $whitelist_filter = isset($_GET['whitelist_filter']) ? sanitize_key(wp_unslash($_GET['whitelist_filter'])) : '';
        if (!in_array($whitelist_filter, array('success', 'failed'), true)) {
            $whitelist_filter = '';
        }
        $per_page = 20;
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $total_items = 0;
        $total_pages = 1;

        if ($this->table_exists()) {
            $where_parts = array();
            $params = array();

            if ($search !== '') {
                $like = '%' . $wpdb->esc_like($search) . '%';
                $where_parts[] = '(minecraft_name LIKE %s OR real_name LIKE %s OR discord_name LIKE %s OR email LIKE %s OR age LIKE %s OR admin_note LIKE %s)';
                array_push($params, $like, $like, $like, $like, $like, $like);
            }

            if ($whitelist_filter === 'success') {
                $where_parts[] = "status = 'accepted' AND webhook_success = '1'";
            } elseif ($whitelist_filter === 'failed') {
                $where_parts[] = "status = 'accepted' AND (webhook_success IS NULL OR webhook_success != '1')";
            }

            $where_sql = $where_parts ? ' WHERE ' . implode(' AND ', $where_parts) : '';

            $total_items = (int) ($params
                ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->table_name}{$where_sql}", $params))
                : $wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name}{$where_sql}"));
            $total_pages = max(1, (int) ceil($total_items / $per_page));
            $paged = min($paged, $total_pages);

            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->table_name}{$where_sql} ORDER BY created_at DESC LIMIT %d OFFSET %d",
                array_merge($params, array($per_page, ($paged - 1) * $per_page))
            ));
        }

        ?>
        <div class="wrap">
            <h1>Minecraft Bewerbungen</h1>

            <?php if (isset($_GET['deleted'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Bewerbung wurde gelöscht.</p></div>
            <?php endif; ?>

            <?php if (!$this->table_exists()) : ?>
                <div class="notice notice-error"><p>Die Datenbanktabelle fehlt. Bitte Plugin deaktivieren und wieder aktivieren.</p></div>
            <?php endif; ?>

            <form method="get" style="margin:16px 0;max-width:700px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <input type="hidden" name="page" value="minecraft-bewerbungen">
                <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Suche: Minecraft-Name, echter Name, Discord-Name, E-Mail, Alter, Notiz" class="regular-text">
                <button class="button button-primary" type="submit">Suchen</button>
                <?php if ($search !== '' || $whitelist_filter !== '') : ?>
                    <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=minecraft-bewerbungen')); ?>">Zurücksetzen</a>
                <?php endif; ?>
            </form>

            <form method="get" style="margin:0 0 16px;display:flex;gap:8px;align-items:center;">
                <input type="hidden" name="page" value="minecraft-bewerbungen">
                <?php if ($search !== '') : ?>
                    <input type="hidden" name="s" value="<?php echo esc_attr($search); ?>">
                <?php endif; ?>
                <label for="whitelist_filter">Whitelist-Status:</label>
                <select id="whitelist_filter" name="whitelist_filter" onchange="this.form.submit()">
                    <option value="" <?php selected($whitelist_filter, ''); ?>>Alle</option>
                    <option value="success" <?php selected($whitelist_filter, 'success'); ?>>✅ Erfolgreich</option>
                    <option value="failed" <?php selected($whitelist_filter, 'failed'); ?>>❌ Fehlgeschlagen / zu prüfen</option>
                </select>
                <noscript><button class="button" type="submit">Filtern</button></noscript>
            </form>

            <?php if ($search !== '' || $whitelist_filter !== '') : ?>
                <p>
                    <?php
                    $filter_label = $whitelist_filter === 'success' ? '✅ Erfolgreich' : ($whitelist_filter === 'failed' ? '❌ Fehlgeschlagen / zu prüfen' : '');
                    if ($search !== '' && $filter_label !== '') {
                        echo esc_html(sprintf('%d Ergebnis(se) für "%s" mit Whitelist-Status "%s"', $total_items, $search, $filter_label));
                    } elseif ($search !== '') {
                        echo esc_html(sprintf('%d Ergebnis(se) für "%s"', $total_items, $search));
                    } else {
                        echo esc_html(sprintf('%d Ergebnis(se) mit Whitelist-Status "%s"', $total_items, $filter_label));
                    }
                    ?>
                </p>
            <?php endif; ?>

            <p class="description" style="margin:0 0 12px;">Nur die wichtigsten Angaben werden hier angezeigt. Echter Name, Discord, Edition, Alter, E-Mail, eigene Fragen und Notiz stehen auf der Detailseite (📋 Details).</p>

            <style>
                @media (max-width: 782px) {
                    .mc-app-admin-table thead { display: none; }
                    .mc-app-admin-table, .mc-app-admin-table tbody { display: block; width: 100%; }
                    .mc-app-admin-table tr {
                        display: flex;
                        flex-direction: column;
                        width: 100%;
                        margin-bottom: 16px;
                        border: 1px solid #dcdcde;
                        border-radius: 8px;
                        overflow: hidden;
                        box-shadow: 0 1px 2px rgba(0,0,0,.06);
                        background: #fff;
                    }
                    .mc-app-admin-table td {
                        display: block;
                        width: auto;
                        border: none;
                        border-bottom: 1px solid #f0f0f1;
                        padding: 10px 14px;
                        overflow-wrap: break-word;
                        word-break: break-word;
                    }
                    .mc-app-admin-table td code {
                        white-space: normal !important;
                        word-break: break-word;
                    }
                    .mc-app-admin-table td[data-label="Whitelist/Webhook"] * {
                        white-space: normal !important;
                        max-width: 100% !important;
                    }
                    .mc-app-admin-table td:last-child { border-bottom: none; }
                    .mc-app-admin-table td::before {
                        content: attr(data-label);
                        display: block;
                        font-size: 11px;
                        text-transform: uppercase;
                        letter-spacing: .03em;
                        color: #787c82;
                        margin-bottom: 3px;
                    }
                    /* Name, Status und die Buttons stehen ganz oben in der Karte,
                       damit man sie ohne Scrollen sofort sieht/antippen kann */
                    .mc-app-admin-table td[data-label="Minecraft"] { order: -3; padding-top: 14px; }
                    .mc-app-admin-table td[data-label="Minecraft"]::before { display: none; }
                    .mc-app-admin-table td[data-label="Minecraft"] strong { font-size: 16px; }
                    .mc-app-admin-table td[data-label="Status"] { order: -2; }
                    .mc-app-admin-table td[data-label="Notiz"] { order: -1.5; }
                    .mc-app-admin-table td[data-label="Aktion"] {
                        order: -1;
                        background: #f6f7f7;
                        padding-top: 14px;
                        padding-bottom: 14px;
                    }
                    .mc-app-admin-table td[data-label="Aktion"]::before { display: none; }
                }
            </style>

            <table class="widefat fixed striped mc-app-admin-table">
                <thead>
                    <tr>
                        <th>Minecraft</th>
                        <th>Status</th>
                        <th>Bearbeitet von</th>
                        <th>Notiz</th>
                        <th>Whitelist/Webhook</th>
                        <th>Datum</th>
                        <th>Aktion</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)) : ?>
                        <tr><td colspan="7"><?php echo $search !== '' ? 'Keine Bewerbungen für diese Suche gefunden.' : 'Noch keine Bewerbungen vorhanden.'; ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $row) : ?>
                            <tr>
                                <td data-label="Minecraft"><a href="<?php echo esc_url(admin_url('admin.php?page=minecraft-bewerbungen&view=' . $row->id)); ?>"><strong><?php echo esc_html($row->minecraft_name); ?></strong></a></td>
                                <td data-label="Status"><strong><?php echo esc_html($this->status_label($row->status)); ?></strong></td>
                                <td data-label="Bearbeitet von"><?php echo !empty($row->decided_by) ? esc_html($row->decided_by) : '<span style="color:#c3c4c7;">–</span>'; ?></td>
                                <td data-label="Notiz"><?php
                                    $note_preview = isset($row->admin_note) ? trim($row->admin_note) : '';
                                    if ($note_preview !== '') {
                                        $short_note = mb_substr($note_preview, 0, 30);
                                        if (mb_strlen($note_preview) > 30) {
                                            $short_note .= '…';
                                        }
                                        $note_tooltip = $note_preview;
                                        if (!empty($row->note_author)) {
                                            $note_tooltip .= "\n– " . $row->note_author;
                                            if (!empty($row->note_updated_at)) {
                                                $note_tooltip .= ' (' . $row->note_updated_at . ')';
                                            }
                                        }
                                        echo '<span title="' . esc_attr($note_tooltip) . '" style="cursor:help;">📝 ' . esc_html($short_note) . '</span>';
                                    } else {
                                        echo '<span style="color:#c3c4c7;">–</span>';
                                    }
                                ?></td>
                                <td data-label="Whitelist/Webhook"><?php echo $this->render_webhook_status_cell($row, 'list'); ?></td>
                                <td data-label="Datum"><?php echo esc_html($row->created_at); ?></td>
                                <td data-label="Aktion">
                                    <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=minecraft-bewerbungen&view=' . $row->id)); ?>" style="display:block;text-align:center;margin-bottom:8px;">📋 Details</a>

                                    <?php if ($row->status === 'pending') : ?>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:6px;">
                                            <?php wp_nonce_field('mc_status_' . $row->id, 'mc_status_nonce'); ?>
                                            <input type="hidden" name="action" value="mc_bewerbung_status">
                                            <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                                            <input type="hidden" name="new_status" value="accepted">
                                            <button class="button button-primary" type="submit">Annehmen + E-Mail</button>
                                        </form>

                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                            <?php wp_nonce_field('mc_status_' . $row->id, 'mc_status_nonce'); ?>
                                            <input type="hidden" name="action" value="mc_bewerbung_status">
                                            <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                                            <input type="hidden" name="new_status" value="rejected">
                                            <button class="button" type="submit">Ablehnen + E-Mail</button>
                                        </form>
                                    <?php elseif ($row->status === 'accepted' && isset($row->webhook_success) && $row->webhook_success !== '1') : ?>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                            <?php wp_nonce_field('mc_retry_' . $row->id, 'mc_retry_nonce'); ?>
                                            <input type="hidden" name="action" value="mc_bewerbung_retry_whitelist">
                                            <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                                            <button class="button button-primary" type="submit">🔁 Zur Whitelist hinzufügen</button>
                                        </form>
                                    <?php elseif ($row->status === 'accepted') : ?>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Spieler wirklich von der Whitelist entfernen?');">
                                            <?php wp_nonce_field('mc_remove_' . $row->id, 'mc_remove_nonce'); ?>
                                            <input type="hidden" name="action" value="mc_bewerbung_remove">
                                            <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                                            <button class="button" type="submit">🗑️ Entfernen</button>
                                        </form>
                                    <?php else : ?>
                                        Bereits bearbeitet
                                    <?php endif; ?>

                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px;" onsubmit="return confirm('Möchtest du diese Bewerbung wirklich dauerhaft löschen? Diese Aktion kann nicht rückgängig gemacht werden.');">
                                        <?php wp_nonce_field('mc_delete_' . $row->id, 'mc_delete_nonce'); ?>
                                        <input type="hidden" name="action" value="mc_bewerbung_delete">
                                        <input type="hidden" name="application_id" value="<?php echo esc_attr($row->id); ?>">
                                        <button class="button button-link-delete" type="submit">Löschen</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ($total_pages > 1) :
                $page_link = function ($p) use ($search, $whitelist_filter) {
                    return admin_url('admin.php?page=minecraft-bewerbungen'
                        . ($search !== '' ? '&s=' . urlencode($search) : '')
                        . ($whitelist_filter !== '' ? '&whitelist_filter=' . urlencode($whitelist_filter) : '')
                        . '&paged=' . $p);
                };
                $window_start = max(1, $paged - 2);
                $window_end = min($total_pages, $paged + 2);
            ?>
                <div style="margin-top:16px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                    <?php if ($paged > 1) : ?>
                        <a class="button" href="<?php echo esc_url($page_link($paged - 1)); ?>">&larr; Zurück</a>
                    <?php endif; ?>
                    <?php if ($window_start > 1) : ?>
                        <a class="button" href="<?php echo esc_url($page_link(1)); ?>">1</a>
                        <?php if ($window_start > 2) echo '<span>…</span>'; ?>
                    <?php endif; ?>
                    <?php for ($p = $window_start; $p <= $window_end; $p++) : ?>
                        <?php if ($p === $paged) : ?>
                            <span class="button button-primary" style="pointer-events:none;"><?php echo (int) $p; ?></span>
                        <?php else : ?>
                            <a class="button" href="<?php echo esc_url($page_link($p)); ?>"><?php echo (int) $p; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($window_end < $total_pages) : ?>
                        <?php if ($window_end < $total_pages - 1) echo '<span>…</span>'; ?>
                        <a class="button" href="<?php echo esc_url($page_link($total_pages)); ?>"><?php echo (int) $total_pages; ?></a>
                    <?php endif; ?>
                    <?php if ($paged < $total_pages) : ?>
                        <a class="button" href="<?php echo esc_url($page_link($paged + 1)); ?>">Weiter &rarr;</a>
                    <?php endif; ?>
                    <span class="description">Seite <?php echo (int) $paged; ?> von <?php echo (int) $total_pages; ?> (<?php echo (int) $total_items; ?> Bewerbungen insgesamt)</span>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $settings = $this->get_settings();

        ?>
        <div class="wrap">
            <h1>Minecraft Bewerbungen – Einstellungen</h1>

            <?php if (isset($_GET['saved'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Einstellungen gespeichert.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['bulk_checked'])) : ?>
                <div class="notice notice-success is-dismissible">
                    <p>
                        Massenprüfung abgeschlossen: <?php echo (int) $_GET['bulk_total']; ?> offene Bewerbung(en) geprüft,
                        davon <?php echo (int) $_GET['bulk_success']; ?> jetzt als erfolgreich whitelistet markiert.
                    </p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('mc_bewerbung_settings', 'mc_settings_nonce'); ?>
                <input type="hidden" name="action" value="mc_bewerbung_settings">

                <h2>Formular-Einstellungen</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="real_name_required">Echter Name als Pflichtfeld</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="real_name_required" name="real_name_required" value="1" <?php checked($settings['real_name_required'], '1'); ?>>
                                Ja, der echte Name muss angegeben werden
                            </label>
                            <p class="description">Wenn deaktiviert, ist das Feld im Formular optional (bleibt aber sichtbar).</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="age_input_mode">Alter abfragen als</label></th>
                        <td>
                            <label style="display:block;margin-bottom:4px;">
                                <input type="radio" id="age_input_mode" name="age_input_mode" value="birthdate" <?php checked($settings['age_input_mode'], 'birthdate'); ?>>
                                Geburtsdatum (Alter wird automatisch berechnet und auf mind. 16 Jahre geprüft)
                            </label>
                            <label style="display:block;">
                                <input type="radio" name="age_input_mode" value="age" <?php checked($settings['age_input_mode'], 'age'); ?>>
                                Alter als Zahl (ebenfalls auf mind. 16 Jahre geprüft)
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="email_field_enabled">E-Mail-Feld anzeigen</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="email_field_enabled" name="email_field_enabled" value="1" <?php checked($settings['email_field_enabled'], '1'); ?>>
                                Ja, das E-Mail-Feld im Bewerbungsformular anzeigen
                            </label>
                            <p class="description">Wenn deaktiviert, wird das Feld im Formular ausgeblendet und keine E-Mail gespeichert.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="email_required">E-Mail als Pflichtfeld</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="email_required" name="email_required" value="1" <?php checked($settings['email_required'], '1'); ?>>
                                Ja, eine E-Mail-Adresse muss angegeben werden
                            </label>
                            <p class="description">Wirkt nur, wenn das E-Mail-Feld oben aktiviert ist.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="prevent_duplicate_pending">Doppelte Bewerbungen verhindern</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="prevent_duplicate_pending" name="prevent_duplicate_pending" value="1" <?php checked($settings['prevent_duplicate_pending'], '1'); ?>>
                                Ja, keine weitere Bewerbung mit demselben Minecraft-Namen zulassen, solange eine Bewerbung dieses Namens noch offen (ausstehend) ist
                            </label>
                        </td>
                    </tr>
                </table>

                <h2>Eigene Fragen</h2>
                <p class="description">Bis zu 5 zusätzliche Fragen für das Bewerbungsformular. Ein leeres Feld wird im Formular nicht angezeigt.</p>
                <table class="form-table">
                    <?php for ($i = 1; $i <= 5; $i++) : ?>
                    <tr>
                        <th><label for="custom_question_<?php echo $i; ?>">Frage <?php echo $i; ?></label></th>
                        <td>
                            <input class="large-text" type="text" id="custom_question_<?php echo $i; ?>" name="custom_question_<?php echo $i; ?>" value="<?php echo esc_attr($settings['custom_question_' . $i]); ?>" placeholder="Leer lassen, um diese Frage auszublenden">
                            <label style="display:block;margin-top:6px;">
                                <input type="checkbox" name="custom_question_<?php echo $i; ?>_required" value="1" <?php checked($settings['custom_question_' . $i . '_required'], '1'); ?>>
                                Pflichtfeld
                            </label>
                        </td>
                    </tr>
                    <?php endfor; ?>
                </table>

                <h2>Benachrichtigung bei neuer Bewerbung</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="admin_notify_enabled">Benachrichtigung aktivieren</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="admin_notify_enabled" name="admin_notify_enabled" value="1" <?php checked($settings['admin_notify_enabled'], '1'); ?>>
                                Ja, mir eine E-Mail senden, wenn eine neue Bewerbung eingeht
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="admin_notify_email">Empfänger-E-Mail</label></th>
                        <td>
                            <input class="regular-text" type="email" id="admin_notify_email" name="admin_notify_email" value="<?php echo esc_attr($settings['admin_notify_email']); ?>" placeholder="deine@email.de">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="admin_notify_subject">Betreff</label></th>
                        <td>
                            <input class="regular-text" id="admin_notify_subject" name="admin_notify_subject" value="<?php echo esc_attr($settings['admin_notify_subject']); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="admin_notify_message">Nachricht</label></th>
                        <td>
                            <textarea class="large-text" rows="8" id="admin_notify_message" name="admin_notify_message"><?php echo esc_textarea($settings['admin_notify_message']); ?></textarea>
                            <p class="description">Platzhalter: {real_name}, {minecraft_name}, {discord_name}, {edition}, {age}, {email}, {custom_answers}</p>
                        </td>
                    </tr>
                </table>

                <h2>Discord-Webhook bei neuer Bewerbung</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="discord_notify_enabled">Discord-Benachrichtigung aktivieren</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="discord_notify_enabled" name="discord_notify_enabled" value="1" <?php checked($settings['discord_notify_enabled'], '1'); ?>>
                                Ja, neue Bewerbungen an einen Discord-Kanal senden
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="discord_webhook_url">Discord-Webhook-URL</label></th>
                        <td>
                            <input class="large-text" type="url" id="discord_webhook_url" name="discord_webhook_url" value="<?php echo esc_attr($settings['discord_webhook_url']); ?>" placeholder="https://discord.com/api/webhooks/...">
                            <p class="description">In Discord: Kanal bearbeiten → Integrationen → Webhooks → Neuer Webhook → Webhook-URL kopieren.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="discord_message">Discord-Nachricht</label></th>
                        <td>
                            <textarea class="large-text" rows="8" id="discord_message" name="discord_message"><?php echo esc_textarea($settings['discord_message']); ?></textarea>
                            <p class="description">Platzhalter: {real_name}, {minecraft_name}, {discord_name}, {edition}, {age}, {email}, {custom_answers}</p>
                        </td>
                    </tr>
                </table>

                <h2>E-Mail</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="from_name">Absendername</label></th>
                        <td>
                            <input class="regular-text" id="from_name" name="from_name" value="<?php echo esc_attr($settings['from_name']); ?>" placeholder="New Block Order">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="from_email">Absender-E-Mail</label></th>
                        <td>
                            <input class="regular-text" type="email" id="from_email" name="from_email" value="<?php echo esc_attr($settings['from_email']); ?>" placeholder="noreply@new-block-order.de">
                            <p class="description">Optional. Wenn leer, nutzt WordPress seine Standardadresse.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="accepted_subject">Betreff bei Annahme</label></th>
                        <td><input class="regular-text" id="accepted_subject" name="accepted_subject" value="<?php echo esc_attr($settings['accepted_subject']); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="accepted_message">Nachricht bei Annahme</label></th>
                        <td>
                            <textarea class="large-text" rows="8" id="accepted_message" name="accepted_message"><?php echo esc_textarea($settings['accepted_message']); ?></textarea>
                            <p class="description">Platzhalter: {minecraft_name}, {real_name}, {discord_name}, {edition}</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="rejected_subject">Betreff bei Ablehnung</label></th>
                        <td><input class="regular-text" id="rejected_subject" name="rejected_subject" value="<?php echo esc_attr($settings['rejected_subject']); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="rejected_message">Nachricht bei Ablehnung</label></th>
                        <td>
                            <textarea class="large-text" rows="8" id="rejected_message" name="rejected_message"><?php echo esc_textarea($settings['rejected_message']); ?></textarea>
                            <p class="description">Platzhalter: {minecraft_name}, {real_name}, {discord_name}, {edition}</p>
                        </td>
                    </tr>
                </table>

                <h2>Formular einbinden</h2>
                <div style="background:#fff;border-left:4px solid #46b450;padding:14px 16px;margin:12px 0 18px;max-width:900px;">
                    <p>Um das Bewerbungsformular auf einer WordPress-Seite anzuzeigen, füge dort einen <strong>Shortcode</strong>-Block ein.</p>
                    <p>Shortcode:</p>
                    <p><code>[minecraft_bewerbung]</code></p>
                    <p>Danach die Seite speichern oder aktualisieren.</p>
                </div>

                <h2>Whitelist Webhook</h2>

                <div style="background:#fff;border-left:4px solid #2271b1;padding:14px 16px;margin:12px 0 18px;max-width:900px;">
                    <h3 style="margin-top:0;">So bindest du den Webhook ein</h3>

                    <p>
                        Der Pfad <code>/whitelist</code> ist <strong>keine WordPress-Seite</strong>.
                        Das ist die Adresse des kleinen Webhook-Programms auf deinem Root-Server.
                    </p>

                    <p>
                        Da deine Webseite über WordPress.com läuft, sollte der Webhook über eine Subdomain laufen, zum Beispiel:
                    </p>

                    <p>
                        <code>https://api.newblockorder.de/whitelist</code>
                    </p>

                    <ol>
                        <li>Erstelle bei deinem Domain-Anbieter einen DNS-Eintrag:<br>
                            <code>A&nbsp;&nbsp;api&nbsp;&nbsp;IP-DEINES-ROOT-SERVERS</code>
                        </li>
                        <li>Auf dem Root-Server läuft das Webhook-Programm intern auf:<br>
                            <code>http://127.0.0.1:8099/whitelist</code>
                        </li>
                        <li>Nginx leitet öffentlich weiter von:<br>
                            <code>https://api.newblockorder.de/whitelist</code><br>
                            nach:<br>
                            <code>http://127.0.0.1:8099/whitelist</code>
                        </li>
                        <li>Trage hier unten als Webhook-URL ein:<br>
                            <code>https://api.newblockorder.de/whitelist</code>
                        </li>
                        <li>Der geheime Schlüssel muss exakt gleich sein wie in der Datei <code>config.json</code> auf dem Root-Server.</li>
                    </ol>

                    <p>
                        Beim Klick auf <strong>Annehmen</strong> sendet WordPress dann automatisch die Bewerbung an den Root-Server.
                        Java wird als <code>whitelist add NAME</code> gesendet, Bedrock als <code>fwhitelist add NAME</code>.
                        Beim Klick auf <strong>Von Whitelist entfernen</strong> wird entsprechend <code>whitelist remove NAME</code>
                        bzw. <code>fwhitelist remove NAME</code> gesendet.
                    </p>
                    <p>
                        Damit dein Root-Server-Skript zwischen Hinzufügen und Entfernen unterscheiden kann, enthält der
                        JSON-Payload zusätzlich ein Feld <code>"action"</code> mit dem Wert <code>"add"</code> oder <code>"remove"</code>
                        (unabhängig vom bereits enthaltenen <code>"command"</code>-Feld). Falls dein Skript den Befehl selbst anhand
                        einer festen Konfiguration baut (statt das <code>command</code>-Feld zu übernehmen), muss es entsprechend
                        um einen "Remove"-Befehl ergänzt werden.
                    </p>
                    <p>
                        Über den Button „🔎 Whitelist-Status prüfen" (erscheint bei angenommenen Bewerbungen ohne bestätigten
                        Erfolg) sendet WordPress zusätzlich <code>"action": "check"</code> mit demselben Payload. Damit das
                        funktioniert, muss dein Root-Server-Skript diese Aktion ebenfalls unterstützen: Es soll <em>keinen</em>
                        Befehl ausführen, sondern nur nachsehen (z. B. mit <code>whitelist list</code> bzw. der Bedrock-Entsprechung
                        oder direkt in der Server-Konfiguration), ob der Spieler aktuell wirklich auf der Whitelist steht, und das
                        Ergebnis im gleichen Format wie oben zurückgeben (<code>success</code>/<code>ok</code>/<code>status</code> +
                        Textfeld). Das deckt den Fall ab, dass ein Spieler direkt am Server-Panel und nicht über dieses Plugin
                        freigeschaltet wurde. Unterstützt dein Skript <code>"check"</code> nicht, kann der Status stattdessen über
                        den Button „✅ Bereits manuell whitelistet" von Hand bestätigt werden.
                    </p>

                    <h3>Wichtig für die Erfolgs-Anzeige</h3>
                    <p>
                        Ein HTTP-200-Status bedeutet nur, dass die Anfrage beim Root-Server angekommen ist – nicht, dass Minecraft
                        den Spieler auch wirklich gefunden hat (z. B. meldet Floodgate bei falsch geschriebenen oder nicht
                        existierenden Bedrock-Namen oft <code>Unknown player</code>). Damit das Plugin das im Backend als
                        „❌ Fehlgeschlagen" statt „✅ Erfolgreich" anzeigen kann, sollte das Webhook-Programm auf dem Root-Server
                        idealerweise die Konsolenausgabe des Minecraft-Befehls unverändert zurückgeben, zum Beispiel:
                    </p>
                    <ul style="list-style:disc;margin-left:20px;">
                        <li>Am zuverlässigsten: JSON mit explizitem Erfolgsfeld, z. B. <code>{"success": false, "message": "Unknown player"}</code> (auch <code>"ok"</code> statt <code>"success"</code> sowie <code>"status"</code> mit "ok"/"failed" werden erkannt). Das Textfeld darf <code>message</code>, <code>output</code>, <code>error</code> oder <code>reason</code> heißen. Dieses Format wird auch bei HTTP-Fehlercodes (z. B. 500) korrekt ausgewertet.</li>
                        <li>Alternativ reicht auch reiner Text wie <code>Added NAME to the whitelist</code> bzw. <code>Unknown player</code> – das Plugin erkennt gängige Erfolgs- und Fehlermeldungen (Deutsch/Englisch) automatisch.</li>
                    </ul>
                    <p>
                        Ist die Antwort nicht eindeutig zuordenbar, zeigt das Backend „⚠️ Bitte prüfen" an – dann lohnt sich ein Blick
                        auf die angezeigte Rohantwort unter dem Badge.
                    </p>
                    <p>
                        Ist oben ein Pfad zur lokalen whitelist.json hinterlegt, verlässt sich das Plugin bei „Annehmen",
                        „Zur Whitelist hinzufügen" und „Von Whitelist entfernen" <strong>nicht blind auf die Webhook-Antwort</strong>:
                        Direkt nach dem Befehl wird zusätzlich in dieser Datei nachgesehen, ob der Spieler tatsächlich (nicht
                        mehr) gelistet ist, und das Ergebnis übernimmt Vorrang. Das fängt genau den Fall ab, dass ein
                        Root-Server-Skript nur meldet "Befehl ausgeführt", ohne zu prüfen, ob Minecraft den Spieler dabei
                        überhaupt gefunden hat.
                    </p>
                </div>

                <table class="form-table">
                    <tr>
                        <th><label for="webhook_url">Webhook-URL</label></th>
                        <td>
                            <input class="regular-text" type="url" id="webhook_url" name="webhook_url" value="<?php echo esc_attr($settings['webhook_url']); ?>" placeholder="https://api.newblockorder.de/whitelist">
                            <p class="description">Diese URL zeigt später auf deinen Root-Server. Wenn das Feld leer ist, wird nur der Status gesetzt und die E-Mail gesendet.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="webhook_secret">Geheimer Schlüssel</label></th>
                        <td>
                            <input class="regular-text" type="text" id="webhook_secret" name="webhook_secret" value="<?php echo esc_attr($settings['webhook_secret']); ?>">
                            <p class="description">Muss später exakt mit dem Secret auf dem Root-Server übereinstimmen.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="whitelist_json_path">Pfad zur lokalen whitelist.json (optional)</label></th>
                        <td>
                            <input class="regular-text" type="text" id="whitelist_json_path" name="whitelist_json_path" value="<?php echo esc_attr($settings['whitelist_json_path']); ?>" placeholder="/var/opt/minecraft/crafty/crafty-4/servers/&lt;server-id&gt;/whitelist.json">
                            <p class="description">
                                Nur ausfüllen, wenn WordPress auf demselben Server läuft und diese Datei lesen kann (z. B. bei
                                Crafty Controller). Wird für „🔎 Whitelist-Status prüfen" dann anstelle des Webhooks direkt
                                ausgelesen – zuverlässiger, weil unabhängig davon, ob der Root-Server die Aktion
                                <code>"check"</code> unterstützt. Deckt auch den Fall ab, dass ein Spieler direkt am Server-Panel
                                whitelistet wurde. Gilt für <strong>Java und Bedrock</strong>: Bedrock-Spieler (Geyser/Floodgate)
                                stehen in derselben Datei, aber mit vorangestelltem „.“ vor dem Namen – das prüft das Plugin
                                automatisch mit.
                            </p>
                            <p class="description">
                                Wichtig bei Bedrock: Xbox-Gamertags lassen sich jederzeit kostenlos ändern, und Floodgate
                                aktualisiert bereits bestehende Einträge in der whitelist.json dabei nachweislich nicht
                                zuverlässig (bekanntes Verhalten, siehe
                                <a href="https://github.com/GeyserMC/Floodgate/issues/67" target="_blank" rel="noopener">GeyserMC/Floodgate#67</a>).
                                Ein Spieler kann also unter einem alten Gamertag weiterhin gültig gelistet sein, auch wenn
                                sein aktueller Name keinen Treffer in der Datei ergibt. Deshalb gilt bei Bedrock nur ein
                                tatsächlicher Namenstreffer als zuverlässiger Beweis – ein „nicht gefunden" führt dort
                                <strong>nicht</strong> automatisch zu „❌ Fehlgeschlagen", sondern die Webhook-Antwort bleibt
                                in diesem Fall maßgeblich. Bei Java ist der Name stabil (Mojang-Konto), dort bleibt „nicht
                                gefunden" weiterhin zuverlässig.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="server_log_path">Pfad zur Server-Log-Datei (optional)</label></th>
                        <td>
                            <input class="regular-text" type="text" id="server_log_path" name="server_log_path" value="<?php echo esc_attr($settings['server_log_path']); ?>" placeholder="/var/opt/minecraft/crafty/crafty-4/servers/&lt;server-id&gt;/logs/latest.log">
                            <p class="description">
                                Ebenfalls nur ausfüllen, wenn WordPress diese Datei lesen kann. Direkt nach „Annehmen" oder
                                „Zur Whitelist hinzufügen"/„Von Whitelist entfernen" liest das Plugin die seither neu
                                geschriebenen Log-Zeilen aus (mit kurzer Wartezeit, da der Befehl serverseitig asynchron
                                ausgeführt wird) und wertet sie genauso aus wie eine Webhook-Antwort. Das fängt Fälle ab, in
                                denen die eigentliche Fehlermeldung nachweislich <strong>nicht</strong> zuverlässig über RCON
                                zurückkommt, sondern nur im Log landet (bekanntes Verhalten bei Bedrock/Floodgate, siehe
                                <a href="https://github.com/GeyserMC/Floodgate/issues/261" target="_blank" rel="noopener">GeyserMC/Floodgate#261</a>).
                                Läuft euer Root-Server-Skript nicht auf demselben Server wie WordPress, leer lassen.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="whitelist_autocheck_enabled">Automatische tägliche Prüfung</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="whitelist_autocheck_enabled" name="whitelist_autocheck_enabled" value="1" <?php checked($settings['whitelist_autocheck_enabled'], '1'); ?>>
                                Ja, einmal täglich automatisch per WP-Cron alle offenen Whitelist-Status prüfen
                            </label>
                            <p class="description">
                                Führt automatisch dieselbe Prüfung aus wie der Button „Alle offenen Whitelist-Status jetzt
                                prüfen" weiter unten – damit muss niemand daran denken, offene Fälle (z. B. nach einer
                                Namenskorrektur oder einer manuellen Freischaltung am Server-Panel) von Hand nachzuprüfen.
                                Deaktivieren, falls das nicht gewünscht ist.
                            </p>
                        </td>
                    </tr>
                </table>

                <h3>Eigene Texte für die Backend-Anzeige (optional)</h3>
                <p class="description" style="max-width:640px;">
                    Standardmäßig zeigt das Backend die Original-Antwort deines Root-Server-Skripts an (z. B. „Unknown player").
                    Falls du keinen Zugriff auf das Skript hast oder lieber einen eigenen, verständlicheren Text zeigen möchtest,
                    kannst du hier feste Texte hinterlegen. Die Original-Antwort bleibt dann trotzdem als Tooltip beim
                    Drüberhovern über die Meldung sichtbar – für die Fehlersuche geht nichts verloren.
                </p>
                <table class="form-table">
                    <tr>
                        <th><label for="webhook_hide_message">Zusatztext komplett ausblenden</label></th>
                        <td>
                            <label>
                                <input type="checkbox" id="webhook_hide_message" name="webhook_hide_message" value="1" <?php checked($settings['webhook_hide_message'], '1'); ?>>
                                Ja, in der Übersichtsliste nur das Badge (✅/❌/⚠️) anzeigen, weder Befehlszeile noch Kurzmeldung
                            </label>
                            <p class="description">
                                Blendet in der <strong>Übersichtsliste</strong> sowohl die Zeile „Befehl: ..." als auch die
                                Kurzmeldung unter dem Badge aus (weder Original-Antwort noch die unten eingestellten eigenen
                                Texte) – in Backend und Bewerbungspanel. Auf der <strong>Detailseite</strong> einer einzelnen
                                Bewerbung bleiben beide weiterhin sichtbar. Praktisch, wenn diese Zusatzinfos in der Liste nur
                                stören, beim gezielten Prüfen einer einzelnen Bewerbung aber hilfreich bleiben.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="webhook_success_text">Text bei Erfolg</label></th>
                        <td>
                            <input class="regular-text" type="text" id="webhook_success_text" name="webhook_success_text" value="<?php echo esc_attr($settings['webhook_success_text']); ?>" placeholder="z. B. Spieler wurde erfolgreich whitelistet.">
                            <p class="description">Leer lassen, um die Original-Antwort des Root-Servers anzuzeigen.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="webhook_failed_text">Text bei Fehlschlag</label></th>
                        <td>
                            <input class="regular-text" type="text" id="webhook_failed_text" name="webhook_failed_text" value="<?php echo esc_attr($settings['webhook_failed_text']); ?>" placeholder="z. B. Fehlgeschlagen – Spieler manuell prüfen.">
                            <p class="description">Leer lassen, um die Original-Antwort des Root-Servers anzuzeigen.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="webhook_warning_text">Text bei unklarer Antwort</label></th>
                        <td>
                            <input class="regular-text" type="text" id="webhook_warning_text" name="webhook_warning_text" value="<?php echo esc_attr($settings['webhook_warning_text']); ?>" placeholder="z. B. Bitte manuell im Server prüfen.">
                            <p class="description">Leer lassen, um die Original-Antwort des Root-Servers anzuzeigen.</p>
                        </td>
                    </tr>
                </table>

                <p><button class="button button-primary" type="submit">Speichern</button></p>
            </form>

            <div class="card" style="max-width:640px;margin-top:20px;padding:16px 20px;">
                <h2>Massenprüfung (manuell oder automatisch täglich)</h2>
                <p class="description">
                    Prüft alle angenommenen Bewerbungen, deren Whitelist-Status noch nicht als erfolgreich bestätigt ist
                    (genau die, bei denen aktuell „🔁 Zur Whitelist hinzufügen"/„🔎 Whitelist-Status prüfen" erscheint), und
                    aktualisiert ihren Status – vorrangig über die lokale whitelist.json, sonst über den Webhook. Praktisch
                    z. B. direkt nach einer Neuinstallation oder dem Eintragen des Pfads zur whitelist.json oben, damit
                    nicht jede Bewerbung einzeln geöffnet werden muss. Läuft zusätzlich automatisch einmal täglich, sofern
                    oben aktiviert.
                </p>
                <?php
                $last_check = get_option('mc_bewerbungen_whitelist_last_check');
                if (is_array($last_check) && !empty($last_check['time'])) :
                ?>
                    <p class="description">
                        Letzter Prüflauf: <strong><?php echo esc_html($last_check['time']); ?></strong> –
                        <?php echo (int) $last_check['total']; ?> geprüft, davon <?php echo (int) $last_check['success']; ?> erfolgreich.
                    </p>
                <?php else : ?>
                    <p class="description">Bisher noch kein Prüflauf durchgeführt.</p>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Alle angenommenen Bewerbungen ohne bestätigten Whitelist-Erfolg jetzt prüfen? Das kann je nach Anzahl etwas dauern.');">
                    <?php wp_nonce_field('mc_bulk_check', 'mc_bulk_check_nonce'); ?>
                    <input type="hidden" name="action" value="mc_bewerbung_bulk_check">
                    <button class="button button-primary" type="submit">Alle offenen Whitelist-Status jetzt prüfen</button>
                </form>
            </div>
        </div>
        <?php
    }

    public function handle_settings_save() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        if (!isset($_POST['mc_settings_nonce']) || !wp_verify_nonce($_POST['mc_settings_nonce'], 'mc_bewerbung_settings')) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        $custom_questions = array();
        for ($i = 1; $i <= 5; $i++) {
            $custom_questions['custom_question_' . $i] = isset($_POST['custom_question_' . $i]) ? trim(sanitize_text_field(wp_unslash($_POST['custom_question_' . $i]))) : '';
            $custom_questions['custom_question_' . $i . '_required'] = isset($_POST['custom_question_' . $i . '_required']) ? '1' : '0';
        }

        $settings = array(
            'real_name_required' => isset($_POST['real_name_required']) ? '1' : '0',
            'age_input_mode' => (isset($_POST['age_input_mode']) && $_POST['age_input_mode'] === 'age') ? 'age' : 'birthdate',
            'email_field_enabled' => isset($_POST['email_field_enabled']) ? '1' : '0',
            'email_required' => isset($_POST['email_required']) ? '1' : '0',
            'prevent_duplicate_pending' => isset($_POST['prevent_duplicate_pending']) ? '1' : '0',
            'admin_notify_enabled' => isset($_POST['admin_notify_enabled']) ? '1' : '0',
            'admin_notify_email' => isset($_POST['admin_notify_email']) ? sanitize_email(wp_unslash($_POST['admin_notify_email'])) : '',
            'admin_notify_subject' => isset($_POST['admin_notify_subject']) ? sanitize_text_field(wp_unslash($_POST['admin_notify_subject'])) : '',
            'admin_notify_message' => isset($_POST['admin_notify_message']) ? sanitize_textarea_field(wp_unslash($_POST['admin_notify_message'])) : '',
            'discord_notify_enabled' => isset($_POST['discord_notify_enabled']) ? '1' : '0',
            'discord_webhook_url' => isset($_POST['discord_webhook_url']) ? esc_url_raw(wp_unslash($_POST['discord_webhook_url'])) : '',
            'discord_message' => isset($_POST['discord_message']) ? sanitize_textarea_field(wp_unslash($_POST['discord_message'])) : '',
            'from_name' => isset($_POST['from_name']) ? sanitize_text_field(wp_unslash($_POST['from_name'])) : '',
            'from_email' => isset($_POST['from_email']) ? sanitize_email(wp_unslash($_POST['from_email'])) : '',
            'accepted_subject' => isset($_POST['accepted_subject']) ? sanitize_text_field(wp_unslash($_POST['accepted_subject'])) : '',
            'accepted_message' => isset($_POST['accepted_message']) ? sanitize_textarea_field(wp_unslash($_POST['accepted_message'])) : '',
            'rejected_subject' => isset($_POST['rejected_subject']) ? sanitize_text_field(wp_unslash($_POST['rejected_subject'])) : '',
            'rejected_message' => isset($_POST['rejected_message']) ? sanitize_textarea_field(wp_unslash($_POST['rejected_message'])) : '',
            'webhook_url' => isset($_POST['webhook_url']) ? esc_url_raw(wp_unslash($_POST['webhook_url'])) : '',
            'webhook_secret' => isset($_POST['webhook_secret']) ? sanitize_text_field(wp_unslash($_POST['webhook_secret'])) : '',
            'whitelist_json_path' => isset($_POST['whitelist_json_path']) ? trim(sanitize_text_field(wp_unslash($_POST['whitelist_json_path']))) : '',
            'server_log_path' => isset($_POST['server_log_path']) ? trim(sanitize_text_field(wp_unslash($_POST['server_log_path']))) : '',
            'whitelist_autocheck_enabled' => isset($_POST['whitelist_autocheck_enabled']) ? '1' : '0',
            'webhook_success_text' => isset($_POST['webhook_success_text']) ? trim(sanitize_text_field(wp_unslash($_POST['webhook_success_text']))) : '',
            'webhook_failed_text' => isset($_POST['webhook_failed_text']) ? trim(sanitize_text_field(wp_unslash($_POST['webhook_failed_text']))) : '',
            'webhook_warning_text' => isset($_POST['webhook_warning_text']) ? trim(sanitize_text_field(wp_unslash($_POST['webhook_warning_text']))) : '',
            'webhook_hide_message' => isset($_POST['webhook_hide_message']) ? '1' : '0',
        );

        $settings = array_merge($settings, $custom_questions);

        update_option($this->option_name, $settings);

        wp_safe_redirect(admin_url('admin.php?page=minecraft-bewerbungen-settings&saved=1'));
        exit;
    }

    private function send_status_email($application, $status) {
        if (empty($application->email) || !is_email($application->email)) {
            return false;
        }

        $settings = $this->get_settings();

        if ($status === 'accepted') {
            $subject = $settings['accepted_subject'];
            $message = $settings['accepted_message'];
        } else {
            $subject = $settings['rejected_subject'];
            $message = $settings['rejected_message'];
        }

        $replacements = array(
            '{minecraft_name}' => $application->minecraft_name,
            '{real_name}' => isset($application->real_name) ? $application->real_name : '',
            '{discord_name}' => !empty($application->discord_name) ? $application->discord_name : '-',
            '{edition}' => $this->edition_label($application->edition),
        );

        $subject = strtr($subject, $replacements);
        $message = strtr($message, $replacements);

        $headers = array('Content-Type: text/plain; charset=UTF-8');

        if (!empty($settings['from_name']) && !empty($settings['from_email']) && is_email($settings['from_email'])) {
            $headers[] = 'From: ' . sanitize_text_field($settings['from_name']) . ' <' . sanitize_email($settings['from_email']) . '>';
        } elseif (!empty($settings['from_name'])) {
            $headers[] = 'From: ' . sanitize_text_field($settings['from_name']) . ' <' . get_option('admin_email') . '>';
        }

        return wp_mail($application->email, $subject, $message, $headers);
    }

    private function call_whitelist_webhook($application, $action = 'add') {
        return MCB_Whitelist_Support::execute_and_verify($this->get_settings(), $application, $action);
    }

    public function handle_delete_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id) {
            wp_die('Ungültige Bewerbung.');
        }

        if (!isset($_POST['mc_delete_nonce']) || !wp_verify_nonce($_POST['mc_delete_nonce'], 'mc_delete_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $wpdb->delete(
            $this->table_name,
            array('id' => $id),
            array('%d')
        );

        wp_safe_redirect(admin_url('admin.php?page=minecraft-bewerbungen&deleted=1'));
        exit;
    }

    public function handle_status_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;
        $new_status = isset($_POST['new_status']) ? sanitize_text_field(wp_unslash($_POST['new_status'])) : '';

        if (!$id || !in_array($new_status, array('accepted', 'rejected'), true)) {
            wp_die('Ungültige Aktion.');
        }

        if (!isset($_POST['mc_status_nonce']) || !wp_verify_nonce($_POST['mc_status_nonce'], 'mc_status_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));

        if (!$application) {
            wp_die('Bewerbung nicht gefunden.');
        }

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen');
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        if ($application->status !== 'pending') {
            wp_safe_redirect($redirect_url);
            exit;
        }

        $webhook_result = '';
        $webhook_success = '';

        if ($new_status === 'accepted') {
            $webhook = $this->call_whitelist_webhook($application);
            $webhook_result = $webhook['message'];
            $webhook_success = $webhook['success'] === true
                ? '1'
                : ($webhook['success'] === false
                    ? '0'
                    : ($webhook['success'] === 'warning' ? 'w' : ''));
        }

        $current_user = wp_get_current_user();
        $decided_by = $current_user && $current_user->exists()
            ? (($current_user->display_name !== '' ? $current_user->display_name : $current_user->user_login) . ' (Backend)')
            : '';

        $wpdb->update(
            $this->table_name,
            array(
                'status' => $new_status,
                'webhook_result' => $webhook_result,
                'webhook_success' => $webhook_success,
                'decided_by' => $decided_by,
                'decided_at' => current_time('mysql'),
            ),
            array('id' => $id),
            array('%s', '%s', '%s', '%s', '%s'),
            array('%d')
        );

        $this->send_status_email($application, $new_status);

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Entfernt einen bereits angenommenen Spieler wieder von der Whitelist
     * (sendet whitelist/fwhitelist remove an den Root-Server) und setzt den Status auf "removed".
     */
    public function handle_whitelist_remove_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id || !isset($_POST['mc_remove_nonce']) || !wp_verify_nonce($_POST['mc_remove_nonce'], 'mc_remove_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen');
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        if (!$application || $application->status !== 'accepted') {
            wp_safe_redirect($redirect_url);
            exit;
        }

        $webhook = $this->call_whitelist_webhook($application, 'remove');
        $webhook_success = $webhook['success'] === true
            ? '1'
            : ($webhook['success'] === false
                ? '0'
                : ($webhook['success'] === 'warning' ? 'w' : ''));

        $current_user = wp_get_current_user();
        $decided_by = $current_user && $current_user->exists()
            ? (($current_user->display_name !== '' ? $current_user->display_name : $current_user->user_login) . ' (Backend)')
            : '';

        $wpdb->update(
            $this->table_name,
            array(
                'status' => 'removed',
                'webhook_result' => $webhook['message'],
                'webhook_success' => $webhook_success,
                'decided_by' => $decided_by,
                'decided_at' => current_time('mysql'),
            ),
            array('id' => $id),
            array('%s', '%s', '%s', '%s', '%s'),
            array('%d')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Sendet den Whitelist-Add-Befehl für eine bereits angenommene Bewerbung erneut
     * (z. B. nachdem der Ingame-Name korrigiert wurde, weil der Server beim ersten
     * Versuch "couldn't find profile" o. ä. gemeldet hat). Der Status bleibt "accepted",
     * es wird keine erneute Annahme-E-Mail verschickt - nur Whitelist-Ergebnis/-Zeitpunkt
     * werden aktualisiert.
     */
    public function handle_whitelist_retry_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id || !isset($_POST['mc_retry_nonce']) || !wp_verify_nonce($_POST['mc_retry_nonce'], 'mc_retry_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen');
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        if (!$application || $application->status !== 'accepted' || $application->webhook_success === '1') {
            wp_safe_redirect($redirect_url);
            exit;
        }

        $webhook = $this->call_whitelist_webhook($application, 'add');
        $webhook_success = $webhook['success'] === true
            ? '1'
            : ($webhook['success'] === false
                ? '0'
                : ($webhook['success'] === 'warning' ? 'w' : ''));

        $current_user = wp_get_current_user();
        $decided_by = $current_user && $current_user->exists()
            ? (($current_user->display_name !== '' ? $current_user->display_name : $current_user->user_login) . ' (Backend)')
            : '';

        $wpdb->update(
            $this->table_name,
            array(
                'webhook_result' => $webhook['message'],
                'webhook_success' => $webhook_success,
                'decided_by' => $decided_by,
                'decided_at' => current_time('mysql'),
            ),
            array('id' => $id),
            array('%s', '%s', '%s', '%s'),
            array('%d')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Liest den Whitelist-Status direkt aus der lokalen whitelist.json (nur wenn
     * WordPress auf demselben Server läuft und der Pfad in den Einstellungen
     * hinterlegt ist). Zuverlässiger als der Webhook, weil unabhängig davon, ob
     * das Root-Server-Skript die Aktion "check" unterstützt, und deckt auch den
     * Fall ab, dass ein Spieler direkt am Server-Panel whitelistet wurde.
     *
     * Bedrock-Spieler (per Geyser/Floodgate) landen in derselben whitelist.json,
     * aber mit vorangestelltem Floodgate-Präfix "." vor dem Namen - das wird beim
     * Abgleich berücksichtigt.
     *
     * Gibt null zurück, wenn diese Prüfung nicht anwendbar ist (kein Pfad
     * hinterlegt), sonst ein Array mit 'success' (true/false/null) und 'message'.
     */
    private function read_local_whitelist_status($application) {
        return MCB_Whitelist_Support::read_local_whitelist_status($this->get_settings(), $application);
    }

    /**
     * Fragt den aktuellen Whitelist-Status ab, ohne einen Add/Remove-Befehl
     * auszuführen - statt blind erneut "add" zu senden. Nutzt vorrangig die lokale
     * whitelist.json (siehe read_local_whitelist_status(), gilt für Java und
     * Bedrock), sonst die Webhook-Aktion "check" beim Root-Server. Deckt den Fall ab, dass
     * ein Spieler direkt am Server-Panel freigeschaltet wurde - liefert weder die
     * lokale Datei noch der Webhook ein eindeutiges Ergebnis, kann der Status
     * stattdessen manuell bestätigt werden.
     */
    public function handle_whitelist_check_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id || !isset($_POST['mc_check_nonce']) || !wp_verify_nonce($_POST['mc_check_nonce'], 'mc_check_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen');
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        if (!$application || $application->status !== 'accepted' || $application->webhook_success === '1') {
            wp_safe_redirect($redirect_url);
            exit;
        }

        $result = $this->resolve_whitelist_check($application);

        $wpdb->update(
            $this->table_name,
            array(
                'webhook_result' => $result['message'],
                'webhook_success' => $result['success'],
            ),
            array('id' => $id),
            array('%s', '%s'),
            array('%d')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Ermittelt den Whitelist-Status einer angenommenen Bewerbung (lokale
     * whitelist.json, sonst Webhook-Aktion "check") - gemeinsam genutzt von
     * handle_whitelist_check_action() (Einzelprüfung) und
     * handle_bulk_check_action() (Massenprüfung). Führt keinen Add/Remove-Befehl
     * aus. Gibt ein Array mit 'success' ('1'/'0'/'w'/'') und 'message' zurück.
     */
    private function resolve_whitelist_check($application) {
        $result = MCB_Whitelist_Support::resolve_check($this->get_settings(), $application);

        return array(
            'message' => $result['message'],
            'success' => MCB_Whitelist_Support::success_to_code($result['success']),
        );
    }

    /**
     * Geht alle angenommenen Bewerbungen ohne bestätigten Whitelist-Erfolg durch
     * und aktualisiert deren Status (siehe resolve_whitelist_check()). Gemeinsam
     * genutzt vom manuellen Massenprüfung-Button (handle_bulk_check_action()) und
     * der täglichen automatischen Prüfung per WP-Cron (run_scheduled_whitelist_check()).
     * Gibt ein Array mit 'total' (Anzahl geprüfter Bewerbungen) und 'success'
     * (davon jetzt als erfolgreich markiert) zurück.
     */
    private function run_bulk_whitelist_check() {
        if (!$this->table_exists()) {
            return array('total' => 0, 'success' => 0);
        }

        global $wpdb;

        $applications = $wpdb->get_results(
            "SELECT * FROM {$this->table_name} WHERE status = 'accepted' AND (webhook_success IS NULL OR webhook_success != '1')"
        );

        $total = count($applications);
        $now_success = 0;

        foreach ($applications as $application) {
            $result = $this->resolve_whitelist_check($application);

            $wpdb->update(
                $this->table_name,
                array(
                    'webhook_result' => $result['message'],
                    'webhook_success' => $result['success'],
                ),
                array('id' => $application->id),
                array('%s', '%s'),
                array('%d')
            );

            if ($result['success'] === '1') {
                $now_success++;
            }
        }

        return array('total' => $total, 'success' => $now_success);
    }

    /**
     * Massenprüfung per Button in den Einstellungen: geht einmalig alle
     * angenommenen Bewerbungen ohne bestätigten Whitelist-Erfolg durch. Gedacht
     * für den Einstieg nach einer Neuinstallation oder nachdem der Pfad zur
     * lokalen whitelist.json eingetragen wurde, damit nicht jede Bewerbung
     * einzeln geprüft werden muss.
     */
    public function handle_bulk_check_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        if (!isset($_POST['mc_bulk_check_nonce']) || !wp_verify_nonce($_POST['mc_bulk_check_nonce'], 'mc_bulk_check')) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        $counts = $this->run_bulk_whitelist_check();
        $this->save_last_autocheck_run($counts);

        wp_safe_redirect(add_query_arg(
            array('bulk_checked' => 1, 'bulk_total' => $counts['total'], 'bulk_success' => $counts['success']),
            admin_url('admin.php?page=minecraft-bewerbungen-settings')
        ));
        exit;
    }

    /**
     * Wird täglich per WP-Cron ausgeführt (siehe Registrierung im Konstruktor),
     * sofern die Einstellung "whitelist_autocheck_enabled" aktiviert ist. Führt
     * dieselbe Massenprüfung wie der manuelle Button aus, damit offene
     * Whitelist-Freischaltungen (z. B. nach einem zwischenzeitlich korrigierten
     * Ingame-Namen oder einer manuellen Freischaltung am Server-Panel) auch ohne
     * Zutun eines Admins irgendwann erkannt werden.
     */
    public function run_scheduled_whitelist_check() {
        $settings = $this->get_settings();
        if ($settings['whitelist_autocheck_enabled'] !== '1') {
            return;
        }

        $counts = $this->run_bulk_whitelist_check();
        $this->save_last_autocheck_run($counts);
    }

    /**
     * Speichert Zeitpunkt und Ergebnis des letzten Prüflaufs (manuell oder per
     * Cron) in einer Option, damit er auf der Einstellungsseite angezeigt
     * werden kann.
     */
    private function save_last_autocheck_run($counts) {
        update_option('mc_bewerbungen_whitelist_last_check', array(
            'time' => current_time('mysql'),
            'total' => (int) $counts['total'],
            'success' => (int) $counts['success'],
        ), false);
    }

    /**
     * Markiert eine angenommene Bewerbung von Hand als erfolgreich gewhitelistet,
     * ohne den Webhook aufzurufen - für den Fall, dass der Spieler nachweislich
     * bereits direkt am Server-Panel freigeschaltet wurde.
     */
    public function handle_whitelist_mark_manual_action() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id || !isset($_POST['mc_manual_nonce']) || !wp_verify_nonce($_POST['mc_manual_nonce'], 'mc_manual_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen');
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        if (!$application || $application->status !== 'accepted' || $application->webhook_success === '1') {
            wp_safe_redirect($redirect_url);
            exit;
        }

        $current_user = wp_get_current_user();
        $label = $current_user && $current_user->exists()
            ? (($current_user->display_name !== '' ? $current_user->display_name : $current_user->user_login) . ' (Backend)')
            : 'Unbekannt';

        $wpdb->update(
            $this->table_name,
            array(
                'webhook_result' => sprintf('Manuell von %s bestätigt (kein Webhook gesendet).', $label),
                'webhook_success' => '1',
            ),
            array('id' => $id),
            array('%s', '%s'),
            array('%d')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Speichert eine interne Admin-Notiz zu einer Bewerbung (nur im Backend sichtbar,
     * wird nie in E-Mails, Discord-Nachrichten oder dem Webhook-Payload verwendet).
     */
    public function handle_note_save() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id || !isset($_POST['mc_note_nonce']) || !wp_verify_nonce($_POST['mc_note_nonce'], 'mc_note_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $note = isset($_POST['admin_note']) ? sanitize_textarea_field(wp_unslash($_POST['admin_note'])) : '';

        $current_user = wp_get_current_user();
        $note_author = $current_user && $current_user->exists()
            ? (($current_user->display_name !== '' ? $current_user->display_name : $current_user->user_login) . ' (Backend)')
            : '';

        $wpdb->update(
            $this->table_name,
            array(
                'admin_note' => $note,
                'note_author' => $note_author,
                'note_updated_at' => current_time('mysql'),
            ),
            array('id' => $id),
            array('%s', '%s', '%s'),
            array('%d')
        );

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen&view=' . $id);
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        wp_safe_redirect(add_query_arg('note_saved', '1', $redirect_url));
        exit;
    }

    /**
     * Erlaubt es, den Ingame-Namen einer Bewerbung nachträglich zu korrigieren
     * (viele Bewerber vertippen sich oder tragen versehentlich einen falschen
     * Namen ein).
     */
    public function handle_name_edit() {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }

        $id = isset($_POST['application_id']) ? absint($_POST['application_id']) : 0;

        if (!$id || !isset($_POST['mc_name_nonce']) || !wp_verify_nonce($_POST['mc_name_nonce'], 'mc_edit_name_' . $id)) {
            wp_die('Sicherheitsprüfung fehlgeschlagen.');
        }

        if (!$this->table_exists()) {
            wp_die('Datenbanktabelle fehlt.');
        }

        global $wpdb;

        $fallback_url = admin_url('admin.php?page=minecraft-bewerbungen&view=' . $id);
        $redirect_url = $this->sanitize_return_url(
            isset($_POST['return_to']) ? $_POST['return_to'] : '',
            $fallback_url
        );

        $application = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));

        if (!$application) {
            wp_die('Bewerbung nicht gefunden.');
        }

        $new_name = isset($_POST['minecraft_name']) ? trim(sanitize_text_field(wp_unslash($_POST['minecraft_name']))) : '';

        if (!$this->valid_minecraft_name($new_name, $application->edition)) {
            wp_safe_redirect(add_query_arg('name_error', '1', $redirect_url));
            exit;
        }

        if ($new_name !== $application->minecraft_name) {
            MCB_Whitelist_Support::ensure_uuid_column();
            $wpdb->update(
                $this->table_name,
                array('minecraft_name' => $new_name, 'bedrock_uuid' => ''),
                array('id' => $id),
                array('%s', '%s'),
                array('%d')
            );
        }

        wp_safe_redirect(add_query_arg('name_saved', '1', $redirect_url));
        exit;
    }
}

final class MCB_Frontend_Portal {
    private $applications_table;
    private $settings_option = 'mc_bewerbungen_safe_settings';
    private $page_option = 'mcb_frontend_portal_page_id';

    public function __construct() {
        global $wpdb;
        $this->applications_table = $wpdb->prefix . 'minecraft_applications';

        register_activation_hook(__FILE__, array($this, 'activate'));
        add_shortcode('minecraft_bewerbungen_portal', array($this, 'render_portal'));
        add_shortcode('mcb_geschuetzt', array($this, 'render_gate'));
        add_action('template_redirect', array($this, 'handle_request'), 1);
    }

    public function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        MCB_Whitelist_Support::install_responses_table();

        $page_id = (int) get_option($this->page_option, 0);
        if (!$page_id || get_post_status($page_id) === false) {
            $page = get_page_by_path('bewerbungen-admin');
            if ($page) {
                $page_id = (int) $page->ID;
                if (strpos((string) $page->post_content, '[minecraft_bewerbungen_portal]') === false) {
                    wp_update_post(array('ID' => $page_id, 'post_content' => '[minecraft_bewerbungen_portal]'));
                }
            } else {
                $page_id = wp_insert_post(array(
                    'post_title' => 'Bewerbungen Admin',
                    'post_name' => 'bewerbungen-admin',
                    'post_content' => '[minecraft_bewerbungen_portal]',
                    'post_status' => 'publish',
                    'post_type' => 'page',
                ));
            }
            if (!is_wp_error($page_id) && $page_id) update_option($this->page_option, (int) $page_id);
        }

        $this->ensure_decision_columns();
    }

    private function portal_url($args = array()) {
        $id = (int) get_option($this->page_option, 0);
        $url = $id ? get_permalink($id) : home_url('/bewerbungen-admin/');
        return $args ? add_query_arg($args, $url) : $url;
    }

    private function table_exists($table) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    /**
     * Ergänzt die (vom Haupt-Plugin verwaltete) Bewerbungstabelle um die Spalten
     * "decided_by"/"decided_at" (wer eine Bewerbung angenommen/abgelehnt/entfernt hat)
     * sowie "note_author"/"note_updated_at" (wer die interne Notiz zuletzt geschrieben
     * bzw. bearbeitet hat), falls diese noch nicht existieren.
     */
    private function ensure_decision_columns() {
        global $wpdb;
        static $checked = false;
        if ($checked) return;
        $checked = true;
        if (!$this->table_exists($this->applications_table)) return;
        $existing = $wpdb->get_col("SHOW COLUMNS FROM {$this->applications_table}", 0);
        if (!in_array('decided_by', $existing, true)) {
            $wpdb->query("ALTER TABLE {$this->applications_table} ADD COLUMN decided_by varchar(100) NOT NULL DEFAULT ''");
        }
        if (!in_array('decided_at', $existing, true)) {
            $wpdb->query("ALTER TABLE {$this->applications_table} ADD COLUMN decided_at datetime DEFAULT NULL");
        }
        if (!in_array('note_author', $existing, true)) {
            $wpdb->query("ALTER TABLE {$this->applications_table} ADD COLUMN note_author varchar(100) NOT NULL DEFAULT ''");
        }
        if (!in_array('note_updated_at', $existing, true)) {
            $wpdb->query("ALTER TABLE {$this->applications_table} ADD COLUMN note_updated_at datetime DEFAULT NULL");
        }
        if (!in_array('custom_answers', $existing, true)) {
            $wpdb->query("ALTER TABLE {$this->applications_table} ADD COLUMN custom_answers longtext DEFAULT ''");
        }
        MCB_Whitelist_Support::ensure_uuid_column();
    }

    /**
     * Anmeldung/Sessions werden nicht mehr von diesem Plugin verwaltet, sondern
     * zentral vom Plugin "NBO Admin Panel". Dieses schützt bereits die WordPress-Seite,
     * auf der dieser Shortcode liegt (eigener Login, eigenes Session-Cookie, Einmal-Token
     * beim Einstieg über eine Kachel) und verwaltet dieselbe Konten-Tabelle
     * (wp_mcb_portal_users). Bis der Besucher hier ankommt, ist er also bereits
     * authentifiziert - eine eigene Passwortabfrage im Shortcode wäre doppelt und
     * entfällt deshalb komplett. Ist das NBO Admin Panel nicht aktiv, gibt es
     * hier bewusst keinen eigenen Login-Fallback mehr.
     */
    private function current_user() {
        if (!class_exists('Nbo_Admin_Panel_Auth')) return null;
        $user = Nbo_Admin_Panel_Auth::get_current_user();
        return $user ?: null;
    }

    private function require_nonce($action) {
        $nonce = isset($_POST['mcb_nonce']) ? sanitize_text_field(wp_unslash($_POST['mcb_nonce'])) : '';
        if (!$nonce || !wp_verify_nonce($nonce, $action)) wp_die('Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden.', 403);
    }

    private function redirect($args = array()) {
        wp_safe_redirect($this->portal_url($args));
        exit;
    }

    private function valid_minecraft_name($name, $edition) {
        $name = trim($name);
        if ($edition === 'bedrock') {
            return preg_match('/^[a-zA-Z0-9_\. ]{3,32}$/', $name) === 1;
        }
        return preg_match('/^[a-zA-Z0-9_]{3,16}$/', $name) === 1;
    }

    public function handle_request() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['mcb_action'])) return;
        $action = sanitize_key(wp_unslash($_POST['mcb_action']));
        global $wpdb;

        $user = $this->current_user();
        if (!$user) $this->redirect(array('mcb_error'=>'session'));
        $this->ensure_decision_columns();

        $id = absint($_POST['application_id'] ?? 0);
        if (in_array($action, array('accept','reject','remove','retry_whitelist','check_whitelist','mark_manual','note','delete','edit_name'), true)) {
            $this->require_nonce('mcb_' . $action . '_' . $id);
            $app = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->applications_table} WHERE id=%d", $id));
            if (!$app) $this->redirect(array('mcb_error'=>'not_found'));

            if ($action === 'edit_name') {
                $new_name = trim(sanitize_text_field(wp_unslash($_POST['minecraft_name'] ?? '')));
                if (!$this->valid_minecraft_name($new_name, $app->edition)) {
                    $this->redirect(array('view'=>$id,'mcb_error'=>'invalid_name'));
                }
                if ($new_name !== $app->minecraft_name) {
                    // Neuer Name = ggf. anderer Spieler: Floodgate-UUID neu ermitteln lassen.
                    $wpdb->update($this->applications_table, array('minecraft_name'=>$new_name,'bedrock_uuid'=>''), array('id'=>$id), array('%s','%s'), array('%d'));
                }
                $this->redirect(array('view'=>$id,'mcb_notice'=>'name'));
            }

            if ($action === 'note') {
                $note = sanitize_textarea_field(wp_unslash($_POST['admin_note'] ?? ''));
                $wpdb->update($this->applications_table, array(
                    'admin_note'=>$note, 'note_author'=>$user->display_name, 'note_updated_at'=>current_time('mysql'),
                ), array('id'=>$id), array('%s','%s','%s'), array('%d'));
                $this->redirect(array('view'=>$id,'mcb_notice'=>'note'));
            }
            if ($action === 'delete') {
                if ($user->role !== 'admin') $this->redirect(array('mcb_error'=>'permission'));
                $wpdb->delete($this->applications_table, array('id'=>$id), array('%d'));
                $this->redirect(array('mcb_notice'=>'deleted'));
            }
            if ($action === 'accept' || $action === 'reject') {
                $status = $action === 'accept' ? 'accepted' : 'rejected';
                $reject_note = '';
                if ($action === 'reject') {
                    $reject_note = trim(sanitize_textarea_field(wp_unslash($_POST['reject_note'] ?? '')));
                    if ($reject_note === '') $this->redirect(array('view'=>$id,'mcb_error'=>'reject_note_required'));
                }
                $webhook = array('success'=>'','result'=>'');
                if ($status === 'accepted') $webhook = $this->send_whitelist($app, 'add');
                $update = array(
                    'status'=>$status, 'webhook_success'=>$webhook['success'], 'webhook_result'=>$webhook['result'],
                    'decided_by'=>$user->display_name, 'decided_at'=>current_time('mysql')
                );
                $formats = array('%s','%s','%s','%s','%s');
                if ($action === 'reject') {
                    $update['admin_note'] = $reject_note;
                    $update['note_author'] = $user->display_name;
                    $update['note_updated_at'] = current_time('mysql');
                    $formats[] = '%s'; $formats[] = '%s'; $formats[] = '%s';
                }
                $wpdb->update($this->applications_table, $update, array('id'=>$id), $formats, array('%d'));
                $this->send_status_email($app, $status);
                $this->redirect(array('view'=>$id,'mcb_notice'=>$status));
            }
            if ($action === 'remove') {
                $webhook = $this->send_whitelist($app, 'remove');
                $wpdb->update($this->applications_table, array(
                    'status'=>'removed', 'webhook_success'=>$webhook['success'], 'webhook_result'=>$webhook['result'],
                    'decided_by'=>$user->display_name, 'decided_at'=>current_time('mysql')
                ), array('id'=>$id), array('%s','%s','%s','%s','%s'), array('%d'));
                $this->redirect(array('view'=>$id,'mcb_notice'=>'removed'));
            }
            if ($action === 'retry_whitelist') {
                if ($app->status !== 'accepted' || $app->webhook_success === '1') $this->redirect(array('view'=>$id,'mcb_error'=>'permission'));
                $webhook = $this->send_whitelist($app, 'add');
                $wpdb->update($this->applications_table, array(
                    'webhook_success'=>$webhook['success'], 'webhook_result'=>$webhook['result'],
                    'decided_by'=>$user->display_name, 'decided_at'=>current_time('mysql')
                ), array('id'=>$id), array('%s','%s','%s','%s'), array('%d'));
                $this->redirect(array('view'=>$id,'mcb_notice'=>'retried'));
            }
            if ($action === 'check_whitelist') {
                if ($app->status !== 'accepted' || $app->webhook_success === '1') $this->redirect(array('view'=>$id,'mcb_error'=>'permission'));
                $result = $this->resolve_whitelist_check($app);
                $wpdb->update($this->applications_table, array(
                    'webhook_success'=>$result['success'], 'webhook_result'=>$result['result'],
                ), array('id'=>$id), array('%s','%s'), array('%d'));
                $this->redirect(array('view'=>$id,'mcb_notice'=>'checked'));
            }
            if ($action === 'mark_manual') {
                if ($app->status !== 'accepted' || $app->webhook_success === '1') $this->redirect(array('view'=>$id,'mcb_error'=>'permission'));
                $wpdb->update($this->applications_table, array(
                    'webhook_success'=>'1',
                    'webhook_result'=>sprintf('Manuell von %s bestätigt (kein Webhook gesendet).', $user->display_name),
                ), array('id'=>$id), array('%s','%s'), array('%d'));
                $this->redirect(array('view'=>$id,'mcb_notice'=>'manual_confirmed'));
            }
        }

        // Konten anlegen/ändern/löschen und Passwörter setzen ist jetzt Sache des
        // Plugins "NBO Admin Panel" (zentrale Mitgliederverwaltung auf derselben
        // Konten-Tabelle) und wird hier bewusst nicht mehr angeboten.
    }

    private function settings() {
        return MCB_Whitelist_Support::get_settings();
    }

    private function send_status_email($app, $status) {
        if (empty($app->email) || !is_email($app->email)) return;
        $s = $this->settings();
        $subject = $status === 'accepted' ? $s['accepted_subject'] : $s['rejected_subject'];
        $message = $status === 'accepted' ? $s['accepted_message'] : $s['rejected_message'];
        $replace = array('{minecraft_name}'=>$app->minecraft_name,'{real_name}'=>$app->real_name,'{discord_name}'=>$app->discord_name,'{edition}'=>$app->edition === 'bedrock' ? 'Bedrock' : 'Java');
        $headers = array('Content-Type: text/plain; charset=UTF-8');
        if (!empty($s['from_email']) && is_email($s['from_email'])) $headers[] = 'From: ' . sanitize_text_field($s['from_name'] ?: get_bloginfo('name')) . ' <' . sanitize_email($s['from_email']) . '>';
        wp_mail($app->email, strtr($subject,$replace), strtr($message,$replace), $headers);
    }

    private function webhook_command($app, $action = 'add') {
        return MCB_Whitelist_Support::webhook_command($app, $action);
    }

    /**
     * Liest den Whitelist-Status direkt aus der lokalen whitelist.json (nur wenn
     * WordPress auf demselben Server läuft und der Pfad in den Einstellungen
     * hinterlegt ist). Siehe Gegenstück in MC_Bewerbungen_Safe_Plugin für Details.
     * Gibt null zurück, wenn nicht anwendbar (kein Pfad hinterlegt).
     */
    private function read_local_whitelist_status($app) {
        return MCB_Whitelist_Support::read_local_whitelist_status($this->settings(), $app);
    }

    private function send_whitelist($app, $action) {
        $result = MCB_Whitelist_Support::execute_and_verify($this->settings(), $app, $action);
        return array(
            'success' => MCB_Whitelist_Support::success_to_code($result['success']),
            'result' => $result['message'],
        );
    }

    /**
     * Ermittelt den Whitelist-Status einer angenommenen Bewerbung (lokale
     * whitelist.json, sonst Webhook-Aktion "check"), ohne einen Add/Remove-Befehl
     * auszuführen. Siehe Gegenstück in MC_Bewerbungen_Safe_Plugin für Details.
     */
    private function resolve_whitelist_check($app) {
        $result = MCB_Whitelist_Support::resolve_check($this->settings(), $app);
        return array(
            'success' => MCB_Whitelist_Support::success_to_code($result['success']),
            'result' => $result['message'],
        );
    }

    /**
     * Baut die Whitelist/Webhook-Anzeige (Befehl + farbiges Badge + Kurzmeldung)
     * für die Detailansicht, statt die Rohantwort unverändert auszugeben.
     */
    private function render_webhook_status($app, $context = 'detail') {
        $attempted = in_array($app->status, array('accepted', 'removed'), true);
        $display_action = $app->status === 'removed' ? 'remove' : 'add';
        $command = $this->webhook_command($app, $display_action);
        $hide_extra = $context === 'list' && $this->settings()['webhook_hide_message'] === '1';

        $html = $hide_extra ? '' : '<p class="mcb-muted" style="margin:0 0 6px;">Befehl: <code>' . esc_html($command) . '</code></p>';

        if (!$attempted) {
            return $html . '<p class="mcb-muted">Wird erst bei „Annehmen" gesendet</p>';
        }

        $success = isset($app->webhook_success) ? $app->webhook_success : '';
        $badge_class = '';
        $badge_text = '– Kein Webhook';

        if ($success === '1') {
            $badge_class = 'ok';
            $badge_text = '✅ Erfolgreich';
        } elseif ($success === '0') {
            $badge_class = 'fail';
            $badge_text = '❌ Fehlgeschlagen';
        } elseif ($success === 'w') {
            $badge_class = 'warn';
            $badge_text = '⚠️ Prüfen';
        }

        $html .= '<p><span class="mcb-badge ' . esc_attr($badge_class) . '">' . esc_html($badge_text) . '</span></p>';

        if (!$hide_extra) {
            $s = $this->settings();
            $raw_result = isset($app->webhook_result) ? trim((string) $app->webhook_result) : '';

            $override = '';
            if ($success === '1' && $s['webhook_success_text'] !== '') {
                $override = $s['webhook_success_text'];
            } elseif ($success === '0' && $s['webhook_failed_text'] !== '') {
                $override = $s['webhook_failed_text'];
            } elseif ($success === 'w' && $s['webhook_warning_text'] !== '') {
                $override = $s['webhook_warning_text'];
            }

            $result_text = $override !== '' ? $override : $raw_result;

            if ($result_text !== '') {
                $tooltip = $raw_result !== '' ? $raw_result : $result_text;
                $html .= '<p style="white-space:normal;word-break:break-word;" title="' . esc_attr($tooltip) . '">' . esc_html($result_text) . '</p>';
            }
        }

        return $html;
    }

    private function esc_status($status) {
        $map = array('pending'=>'Ausstehend','accepted'=>'Angenommen','rejected'=>'Abgelehnt','removed'=>'Von Whitelist entfernt');
        return $map[$status] ?? 'Ausstehend';
    }

    /**
     * Kurzvorschau der internen Notiz für die Übersichtstabelle (mit vollem Text als Tooltip).
     */
    private function note_preview_html($note, $author = '', $updated_at = '') {
        $note = trim((string) $note);
        if ($note === '') return '<span class="mcb-muted">–</span>';
        $short = mb_substr($note, 0, 30);
        if (mb_strlen($note) > 30) $short .= '…';
        $tooltip = $note;
        if ($author !== '') {
            $tooltip .= "\n– " . $author;
            if ($updated_at !== '') $tooltip .= ' (' . $updated_at . ')';
        }
        return '<span title="'.esc_attr($tooltip).'" style="cursor:help;">📝 '.esc_html($short).'</span>';
    }

    private function notice() {
        $n = sanitize_key($_GET['mcb_notice'] ?? ''); $e = sanitize_key($_GET['mcb_error'] ?? '');
        $ok = array('note'=>'Notiz gespeichert.','name'=>'Ingame-Name gespeichert.','accepted'=>'Bewerbung angenommen.','rejected'=>'Bewerbung abgelehnt.','removed'=>'Spieler von der Whitelist entfernt.','deleted'=>'Bewerbung gelöscht.','retried'=>'Erneut zur Whitelist gesendet.','checked'=>'Whitelist-Status geprüft.','manual_confirmed'=>'Als manuell whitelistet markiert.');
        $bad = array('session'=>'Bitte über das Admin-Panel einloggen.','not_found'=>'Bewerbung nicht gefunden.','permission'=>'Keine Berechtigung.','reject_note_required'=>'Bitte vor dem Ablehnen eine Notiz/Begründung eingeben.','invalid_name'=>'Ungültiger Ingame-Name (Zeichen/Länge prüfen).');
        if ($n && isset($ok[$n])) return '<div class="mcb-notice">'.esc_html($ok[$n]).'</div>';
        if ($e && isset($bad[$e])) return '<div class="mcb-notice mcb-error">'.esc_html($bad[$e]).'</div>';
        return '';
    }

    private function styles() {
        return '<style>.mcbp,.mcbp *{box-sizing:border-box}.mcbp{max-width:1180px;margin:35px auto;padding:0 18px;font-family:inherit;color:var(--nbo-text)}.mcbp h1,.mcbp h2,.mcbp h3,.mcbp h4{text-transform:none;color:var(--nbo-text)}.mcb-card{background:var(--nbo-card);border:1px solid color-mix(in srgb, var(--nbo-primary) 25%, transparent);border-radius:18px;padding:26px;box-shadow:0 16px 45px rgba(0,0,0,.35)}.mcb-login{max-width:480px;margin:60px auto}.mcb-title{margin:0 0 8px}.mcb-muted{color:color-mix(in srgb, var(--nbo-text) 65%, transparent)}.mcb-field{margin:15px 0}.mcb-field label{display:block;font-weight:700;margin-bottom:7px}.mcb-field input,.mcb-field textarea,.mcb-field select,.mcb-search input{width:100%;padding:12px 13px;border:1px solid color-mix(in srgb, var(--nbo-primary) 40%, transparent);border-radius:10px;background:var(--nbo-bg);color:var(--nbo-text);font-size:16px}.mcb-btn{display:inline-block;border:0;border-radius:10px;padding:11px 16px;background:var(--nbo-primary);color:var(--nbo-bg)!important;font-weight:700;cursor:pointer;text-decoration:none}.mcb-btn.secondary{background:color-mix(in srgb, var(--nbo-primary) 15%, var(--nbo-card));color:var(--nbo-text)!important}.mcb-btn.danger{background:#a52b2b;color:#fff!important}.mcb-top{display:flex;justify-content:space-between;align-items:center;gap:15px;margin-bottom:20px}.mcb-nav,.mcb-actions{display:flex;gap:8px;flex-wrap:wrap}.mcb-actions form{margin:0}.mcb-notice{padding:13px 15px;margin-bottom:16px;border-radius:10px;background:#e2f5e6;border:1px solid #72b27e;color:#0d4f1a}.mcb-error{background:#fde4e4;border-color:#d98787;color:#842029}.mcb-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:18px 0}.mcb-stat,.mcb-box{padding:18px;border:1px solid color-mix(in srgb, var(--nbo-primary) 20%, transparent);border-radius:13px;background:var(--nbo-card)}.mcb-stat{display:block;text-decoration:none;color:inherit;cursor:pointer;transition:border-color .15s,background .15s}.mcb-stat:hover{border-color:var(--nbo-primary)}.mcb-stat.active{border-color:var(--nbo-primary);background:color-mix(in srgb, var(--nbo-primary) 15%, var(--nbo-card))}.mcb-table{width:100%;border-collapse:collapse}.mcb-table th,.mcb-table td{text-align:left;padding:12px;border-bottom:1px solid color-mix(in srgb, var(--nbo-text) 12%, transparent);vertical-align:top}.mcb-detail{display:grid;grid-template-columns:2fr 1fr;gap:18px}.mcb-reason{white-space:pre-wrap;overflow-wrap:anywhere;background:var(--nbo-bg);padding:14px;border-radius:9px;border:1px solid color-mix(in srgb, var(--nbo-primary) 20%, transparent)}.mcb-badge{display:inline-block;padding:4px 9px;border-radius:20px;background:color-mix(in srgb, var(--nbo-primary) 12%, var(--nbo-card))}.mcb-badge.ok{background:#e2f5e6;color:#1c5e2b;border:1px solid #72b27e}.mcb-badge.fail{background:#fde4e4;color:#7a2020;border:1px solid #d98787}.mcb-badge.warn{background:#fbead0;color:#7a5b00;border:1px solid #e0b357}.mcb-search{display:flex;gap:8px;margin:15px 0}.mcb-search input{flex:1}.mcb-inline{display:grid;grid-template-columns:1fr 1fr 1fr 1fr auto;gap:8px;align-items:end}@media(max-width:780px){.mcb-top,.mcb-search{align-items:stretch;flex-direction:column}.mcb-grid,.mcb-detail,.mcb-inline{grid-template-columns:1fr}.mcb-table thead{display:none}.mcb-table,.mcb-table tbody,.mcb-table tr,.mcb-table td{display:block;width:100%}.mcb-table tr{border:1px solid color-mix(in srgb, var(--nbo-primary) 20%, transparent);border-radius:12px;margin-bottom:14px;padding:8px}.mcb-table td{border:0}.mcb-table td:before{content:attr(data-label);display:block;font-size:11px;text-transform:uppercase;color:color-mix(in srgb, var(--nbo-text) 60%, transparent);margin-bottom:3px}}</style>';
    }

    public function render_portal() {
        global $wpdb;
        ob_start(); echo $this->styles(); echo '<div class="mcbp">'; echo $this->notice();

        $user = $this->current_user();
        if (!$user) {
            echo '<div class="mcb-card mcb-login"><h1 class="mcb-title">Zugang eingeschränkt</h1><p class="mcb-muted">Bitte über das Admin-Panel einloggen, um die Bewerbungsverwaltung zu öffnen.</p></div></div>'; return ob_get_clean();
        }
        echo '<div class="mcb-top"><div><h1 class="mcb-title">Bewerbungen</h1><div class="mcb-muted">Angemeldet als '.esc_html($user->display_name).' · '.esc_html($user->role === 'admin' ? 'Administrator' : 'Moderator').'</div></div><div class="mcb-nav"><a class="mcb-btn secondary" href="'.esc_url($this->portal_url()).'">Übersicht</a></div></div>';

        if (!$this->table_exists($this->applications_table)) { echo '<div class="mcb-card"><h2>Bewerbungstabelle nicht gefunden</h2><p>Das ursprüngliche Plugin „Minecraft Bewerbungen“ muss installiert und mindestens einmal aktiviert sein.</p></div></div>'; return ob_get_clean(); }
        $this->ensure_decision_columns();

        $view = absint($_GET['view'] ?? 0);
        if ($view) {
            $app = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->applications_table} WHERE id=%d",$view));
            if (!$app) { echo '<div class="mcb-card">Bewerbung nicht gefunden.</div></div>'; return ob_get_clean(); }
            $app = MCB_Whitelist_Support::ensure_bedrock_uuid($app);
            $uuid_html = '';
            if ($app->edition === 'bedrock') {
                $uuid_html = '<p><strong>Floodgate-UUID:</strong> '.(!empty($app->bedrock_uuid) ? '<code>'.esc_html($app->bedrock_uuid).'</code>' : '<span class="mcb-muted">nicht ermittelbar (Gamertag prüfen) – es wird der Name gesendet</span>').'</p>';
            }
            $custom_answers_html = '';
            foreach (MCB_Whitelist_Support::decode_custom_answers(isset($app->custom_answers) ? $app->custom_answers : '') as $entry) {
                $custom_answers_html .= '<h3>' . esc_html($entry['question']) . '</h3><div class="mcb-reason">' . nl2br(esc_html($entry['answer'] !== '' ? $entry['answer'] : '–')) . '</div>';
            }
            echo '<div class="mcb-detail"><div><div class="mcb-card"><a href="'.esc_url($this->portal_url()).'">← Zurück</a><div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;"><h2 id="mcb-name-display" style="text-transform:none;margin:14px 0 0;">'.esc_html($app->minecraft_name).'</h2><button type="button" class="mcb-btn secondary" style="padding:4px 10px;font-size:13px;" onclick="document.getElementById(\'mcb-name-display\').style.display=\'none\';this.style.display=\'none\';document.getElementById(\'mcb-name-edit-form\').style.display=\'flex\';document.getElementById(\'mcb-name-edit-input\').focus();">✏️ Namen korrigieren</button></div><form id="mcb-name-edit-form" method="post" style="display:none;gap:8px;align-items:center;margin:8px 0 4px;">';
            wp_nonce_field('mcb_edit_name_'.$app->id,'mcb_nonce');
            echo '<input type="hidden" name="mcb_action" value="edit_name"><input type="hidden" name="application_id" value="'.esc_attr($app->id).'"><input id="mcb-name-edit-input" type="text" name="minecraft_name" value="'.esc_attr($app->minecraft_name).'" style="width:auto;" required><button class="mcb-btn">Speichern</button></form><p><span class="mcb-badge">'.esc_html($this->esc_status($app->status)).'</span></p><div class="mcb-box"><p><strong>Echter Name:</strong> '.esc_html($app->real_name ?: '–').'</p><p><strong>Discord:</strong> '.esc_html($app->discord_name ?: '–').'</p><p><strong>Edition:</strong> '.esc_html($app->edition === 'bedrock'?'Bedrock':'Java').'</p>'.$uuid_html.'<p><strong>Alter:</strong> '.esc_html($app->age).'</p><p><strong>E-Mail:</strong> '.esc_html($app->email ?: '–').'</p><p><strong>Datum:</strong> '.esc_html($app->created_at).'</p>'.(!empty($app->decided_by) ? '<p><strong>Entschieden von:</strong> '.esc_html($app->decided_by).' am '.esc_html($app->decided_at).'</p>' : '').'</div>'.$custom_answers_html.'</div><div class="mcb-card"><h3>Interne Notiz</h3>'.(!empty($app->note_author) ? '<p class="mcb-muted">Zuletzt bearbeitet von <strong>'.esc_html($app->note_author).'</strong>'.(!empty($app->note_updated_at) ? ' am '.esc_html($app->note_updated_at) : '').'.</p>' : '').'<form method="post">'; wp_nonce_field('mcb_note_'.$app->id,'mcb_nonce'); echo '<input type="hidden" name="mcb_action" value="note"><input type="hidden" name="application_id" value="'.esc_attr($app->id).'"><div class="mcb-field"><textarea name="admin_note" rows="7">'.esc_textarea($app->admin_note).'</textarea></div><button class="mcb-btn">Notiz speichern</button></form></div></div><aside><div class="mcb-card"><h3>Aktionen</h3><div class="mcb-actions">';
            if ($app->status === 'pending') {
                $this->action_form('accept',$app->id,'Annehmen + E-Mail','mcb-btn');
                echo '<form method="post" style="width:100%;margin-top:8px;">'; wp_nonce_field('mcb_reject_'.$app->id,'mcb_nonce'); echo '<input type="hidden" name="mcb_action" value="reject"><input type="hidden" name="application_id" value="'.esc_attr($app->id).'"><div class="mcb-field"><label>Ablehnungsgrund (Pflichtfeld, wird als interne Notiz gespeichert)</label><textarea name="reject_note" rows="3" required placeholder="Warum wird abgelehnt?"></textarea></div><button class="mcb-btn secondary">Ablehnen + E-Mail</button></form>';
            }
            if ($app->status === 'accepted' && $app->webhook_success !== '1') {
                $this->action_form('retry_whitelist',$app->id,'🔁 Zur Whitelist hinzufügen','mcb-btn');
                $this->action_form('check_whitelist',$app->id,'🔎 Whitelist-Status prüfen','mcb-btn secondary');
                $this->action_form('mark_manual',$app->id,'✅ Bereits manuell whitelistet','mcb-btn secondary','Wurde der Spieler bereits direkt am Server-Panel (ohne diesen Webhook) whitelistet? Der Status wird dann ohne erneuten Webhook-Aufruf als erfolgreich markiert.');
            }
            if ($app->status === 'accepted' && $app->webhook_success === '1') $this->action_form('remove',$app->id,'Von Whitelist entfernen','mcb-btn secondary');
            if ($user->role === 'admin') $this->action_form('delete',$app->id,'Dauerhaft löschen','mcb-btn danger',true);
            echo '</div><hr><p><strong>Webhook</strong></p>'.$this->render_webhook_status($app).'</div></aside></div></div>'; return ob_get_clean();
        }

        $search = sanitize_text_field(wp_unslash($_GET['mcb_s'] ?? ''));
        $status_filter = sanitize_key(wp_unslash($_GET['mcb_status'] ?? ''));
        if (!in_array($status_filter, array('pending','accepted','rejected'), true)) $status_filter = '';
        $whitelist_filter = sanitize_key(wp_unslash($_GET['mcb_whitelist'] ?? ''));
        if (!in_array($whitelist_filter, array('success', 'failed'), true)) $whitelist_filter = '';

        $per_page = 20;
        $page_num = isset($_GET['mcb_page']) ? max(1, absint($_GET['mcb_page'])) : 1;

        $where = array(); $params = array();
        if ($search !== '') {
            $like = '%'.$wpdb->esc_like($search).'%';
            $where[] = '(minecraft_name LIKE %s OR real_name LIKE %s OR discord_name LIKE %s OR email LIKE %s OR admin_note LIKE %s)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if ($status_filter !== '') { $where[] = 'status = %s'; $params[] = $status_filter; }
        if ($whitelist_filter === 'success') {
            $where[] = "status = 'accepted' AND webhook_success = '1'";
        } elseif ($whitelist_filter === 'failed') {
            $where[] = "status = 'accepted' AND (webhook_success IS NULL OR webhook_success != '1')";
        }
        $where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $total_items = (int) ($params
            ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->applications_table}{$where_sql}", $params))
            : $wpdb->get_var("SELECT COUNT(*) FROM {$this->applications_table}{$where_sql}"));
        $total_pages = max(1, (int) ceil($total_items / $per_page));
        $page_num = min($page_num, $total_pages);

        $sql = "SELECT * FROM {$this->applications_table}{$where_sql} ORDER BY created_at DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($params, array($per_page, ($page_num - 1) * $per_page))));

        $counts=$wpdb->get_results("SELECT status,COUNT(*) amount FROM {$this->applications_table} GROUP BY status",OBJECT_K); $count=function($s)use($counts){return isset($counts[$s])?(int)$counts[$s]->amount:0;};
        echo '<div class="mcb-grid">';
        foreach (array('pending'=>'Ausstehend','accepted'=>'Angenommen','rejected'=>'Abgelehnt') as $st=>$label) {
            $active = $status_filter === $st;
            $url = $active ? $this->portal_url() : $this->portal_url(array('mcb_status'=>$st));
            echo '<a class="mcb-stat'.($active?' active':'').'" href="'.esc_url($url).'"><strong>'.$count($st).'</strong><br>'.$label.'</a>';
        }
        echo '</div><div class="mcb-card"><form method="get" class="mcb-search"><input type="hidden" name="mcb_status" value="'.esc_attr($status_filter).'"><input name="mcb_s" value="'.esc_attr($search).'" placeholder="Bewerbungen durchsuchen"><button class="mcb-btn">Suchen</button></form>';
        echo '<form method="get" style="display:flex;gap:8px;align-items:center;margin:0 0 15px;"><input type="hidden" name="mcb_status" value="'.esc_attr($status_filter).'"><input type="hidden" name="mcb_s" value="'.esc_attr($search).'"><label for="mcb_whitelist" class="mcb-muted">Whitelist-Status:</label><select id="mcb_whitelist" name="mcb_whitelist" onchange="this.form.submit()">'
            .'<option value=""'.selected($whitelist_filter, '', false).'>Alle</option>'
            .'<option value="success"'.selected($whitelist_filter, 'success', false).'>✅ Erfolgreich</option>'
            .'<option value="failed"'.selected($whitelist_filter, 'failed', false).'>❌ Fehlgeschlagen / zu prüfen</option>'
            .'</select><noscript><button class="mcb-btn secondary" type="submit">Filtern</button></noscript></form>';
        if ($status_filter !== '' || $whitelist_filter !== '') {
            $reset_url = $this->portal_url(array('mcb_s' => $search));
            $filter_bits = array();
            if ($status_filter !== '') $filter_bits[] = esc_html($this->esc_status($status_filter));
            if ($whitelist_filter !== '') $filter_bits[] = $whitelist_filter === 'success' ? '✅ Erfolgreich' : '❌ Fehlgeschlagen / zu prüfen';
            echo '<p class="mcb-muted">Gefiltert nach: <strong>'.implode(' · ', $filter_bits).'</strong> · <a href="'.esc_url($reset_url).'">Filter zurücksetzen</a></p>';
        }
        echo '<table class="mcb-table"><thead><tr><th>Minecraft</th><th>Name</th><th>Status</th><th>Whitelist</th><th>Notiz</th><th>Bearbeitet von</th><th>Datum</th><th></th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="8">Keine Bewerbungen gefunden.</td></tr>';
        foreach ($rows as $r) echo '<tr><td data-label="Minecraft"><strong>'.esc_html($r->minecraft_name).'</strong></td><td data-label="Name">'.esc_html($r->real_name ?: '–').'</td><td data-label="Status">'.esc_html($this->esc_status($r->status)).'</td><td data-label="Whitelist">'.$this->render_webhook_status($r, 'list').'</td><td data-label="Notiz">'.$this->note_preview_html($r->admin_note, $r->note_author ?? '', $r->note_updated_at ?? '').'</td><td data-label="Bearbeitet von">'.(!empty($r->decided_by) ? esc_html($r->decided_by) : '<span class="mcb-muted">–</span>').'</td><td data-label="Datum">'.esc_html($r->created_at).'</td><td><a class="mcb-btn secondary" href="'.esc_url($this->portal_url(array('view'=>$r->id))).'">Öffnen</a></td></tr>';
        echo '</tbody></table>';

        if ($total_pages > 1) {
            $page_link = function ($p) use ($search, $status_filter, $whitelist_filter) {
                return $this->portal_url(array('mcb_s' => $search, 'mcb_status' => $status_filter, 'mcb_whitelist' => $whitelist_filter, 'mcb_page' => $p));
            };
            $window_start = max(1, $page_num - 2);
            $window_end = min($total_pages, $page_num + 2);

            echo '<div style="margin-top:14px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">';
            if ($page_num > 1) echo '<a class="mcb-btn secondary" href="'.esc_url($page_link($page_num - 1)).'">&larr; Zurück</a>';
            if ($window_start > 1) {
                echo '<a class="mcb-btn secondary" href="'.esc_url($page_link(1)).'">1</a>';
                if ($window_start > 2) echo '<span>…</span>';
            }
            for ($p = $window_start; $p <= $window_end; $p++) {
                echo $p === $page_num
                    ? '<span class="mcb-btn" style="pointer-events:none;">'.(int) $p.'</span>'
                    : '<a class="mcb-btn secondary" href="'.esc_url($page_link($p)).'">'.(int) $p.'</a>';
            }
            if ($window_end < $total_pages) {
                if ($window_end < $total_pages - 1) echo '<span>…</span>';
                echo '<a class="mcb-btn secondary" href="'.esc_url($page_link($total_pages)).'">'.(int) $total_pages.'</a>';
            }
            if ($page_num < $total_pages) echo '<a class="mcb-btn secondary" href="'.esc_url($page_link($page_num + 1)).'">Weiter &rarr;</a>';
            echo '<span class="mcb-muted">Seite '.(int) $page_num.' von '.(int) $total_pages.' ('.(int) $total_items.' Bewerbungen insgesamt)</span>';
            echo '</div>';
        }

        echo '</div></div>'; return ob_get_clean();
    }

    /**
     * Shortcode [mcb_geschuetzt]...[/mcb_geschuetzt]: blendet beliebigen Seiteninhalt
     * nur für Besucher ein, die über das Plugin "NBO Admin Panel" eingeloggt sind
     * (siehe current_user()). Eine eigene Login-Abfrage gibt es hier bewusst nicht
     * mehr - Anmeldung und Sessions sind vollständig Sache des Admin Panels.
     */
    public function render_gate($atts, $content = null) {
        ob_start();
        echo $this->styles();
        echo '<div class="mcbp">';
        echo $this->notice();

        $user = $this->current_user();

        if (!$user) {
            echo '<div class="mcb-card mcb-login"><h1 class="mcb-title">Zugang eingeschränkt</h1><p class="mcb-muted">Bitte über das Admin-Panel einloggen, um diesen Inhalt zu sehen.</p></div>';
            echo '</div>';
            return ob_get_clean();
        }

        echo '<div class="mcb-top"><div class="mcb-muted">Angemeldet als ' . esc_html($user->display_name) . '</div></div>';
        echo do_shortcode((string) $content);
        echo '</div>';

        return ob_get_clean();
    }

    private function action_form($action,$id,$label,$class,$confirm=false) {
        $confirm_text = is_string($confirm) ? $confirm : ($confirm ? 'Wirklich dauerhaft löschen?' : '');
        echo '<form method="post"'.($confirm_text !== '' ? ' onsubmit="return confirm(\''.esc_js($confirm_text).'\')"' : '').'>';
        wp_nonce_field('mcb_'.$action.'_'.$id,'mcb_nonce');
        echo '<input type="hidden" name="mcb_action" value="'.esc_attr($action).'"><input type="hidden" name="application_id" value="'.esc_attr($id).'"><button class="'.esc_attr($class).'">'.esc_html($label).'</button></form>';
    }
}

new MC_Bewerbungen_Safe_Plugin();
new MCB_Frontend_Portal();
