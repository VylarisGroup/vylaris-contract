<?php

declare(strict_types=1);

namespace App\Modules\Deadlines;

use App\Core\Clock;
use App\Core\Database;
use App\Core\ForbiddenException;
use App\Models\Principal;
use App\Modules\Audit\AuditLogger;
use App\Services\AccessControl;

/**
 * Kalenderexport (iCalendar, RFC 5545) offener Fristen. Es werden ausschliesslich Fristen sichtbarer Verträge exportiert;
 * der Export ist ein Download für die angemeldete Person (keine öffentliche Abo-Adresse, daher kein Geheimnis in einer URL).
 */
final class CalendarExport
{
    private const KINDS = [
        'contract_end' => 'Vertragsende', 'notice' => 'Kündigungsfrist', 'auto_renewal' => 'Automatische Verlängerung',
        'payment' => 'Zahlung', 'performance' => 'Leistung', 'custom' => 'Frist',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly AccessControl $ac,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return string iCalendar-Inhalt */
    public function export(Principal $p, ?int $contractId, string $baseUrl): string
    {
        if ($p->isExternal() || $p->tenantId === null) {
            throw new ForbiddenException();
        }
        [$vis, $vp] = $this->ac->visibleContractsSql($p, 'c');
        $where = ["({$vis})", "d.status = 'open'", 'd.due_date >= ?'];
        $params = [...$vp, $this->clock->now()->modify('-30 days')->format('Y-m-d')];
        if ($contractId !== null) {
            $where[] = 'c.id = ?';
            $params[] = $contractId;
        }
        $rows = $this->db->all(
            'SELECT d.id, d.kind, d.due_date, d.label, d.remind_days_before, c.id AS contract_id, c.contract_number, c.title
               FROM contract_deadlines d JOIN contracts c ON c.id = d.contract_id AND c.tenant_id = d.tenant_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY d.due_date, d.id LIMIT 2000',
            $params,
        );
        $this->audit->log('export.deadlines_ics', 'success', $p->tenantId, $p->userId, 'export', $contractId, ['events' => count($rows)]);
        return self::build($rows, $baseUrl, $this->clock->now());
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    public static function build(array $rows, string $baseUrl, \DateTimeImmutable $now): string
    {
        $base = rtrim($baseUrl, '/');
        $host = parse_url($base, PHP_URL_HOST) ?: 'vertragsplattform';
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Vertragsplattform//Fristen//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:Vertragsfristen'];
        $stamp = $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        foreach ($rows as $r) {
            $due = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $r['due_date']);
            if ($due === false) {
                continue;
            }
            $kind = self::KINDS[(string) $r['kind']] ?? 'Frist';
            $reminders = array_filter(array_map('intval', (array) json_decode((string) ($r['remind_days_before'] ?? '[]'), true)), static fn (int $n): bool => $n > 0 && $n <= 365);
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:deadline-' . (int) $r['id'] . '@' . $host;
            $lines[] = 'DTSTAMP:' . $stamp;
            $lines[] = 'DTSTART;VALUE=DATE:' . $due->format('Ymd');
            $lines[] = 'DTEND;VALUE=DATE:' . $due->modify('+1 day')->format('Ymd');
            $lines[] = 'SUMMARY:' . self::esc($kind . ': ' . $r['label'] . ' (' . $r['contract_number'] . ')');
            $lines[] = 'DESCRIPTION:' . self::esc($r['contract_number'] . ' – ' . $r['title']);
            $lines[] = 'URL:' . $base . '/vertraege/' . (int) $r['contract_id'];
            $lines[] = 'CATEGORIES:' . self::esc($kind);
            $lines[] = 'TRANSP:TRANSPARENT';
            if ($reminders !== []) {
                $lines[] = 'BEGIN:VALARM';
                $lines[] = 'ACTION:DISPLAY';
                $lines[] = 'DESCRIPTION:' . self::esc('Frist bald fällig: ' . $r['label']);
                $lines[] = 'TRIGGER:-P' . max($reminders) . 'D';
                $lines[] = 'END:VALARM';
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    /** Textwerte nach RFC 5545 maskieren (Backslash, Semikolon, Komma, Zeilenumbruch). */
    public static function esc(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\\,', '\\n'], $s);
    }

    /** Zeilen auf höchstens 75 Oktette falten (UTF-8-sicher). */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $cur = '';
        $limit = 75;
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (strlen($cur) + strlen($ch) > $limit) {
                $out .= ($out === '' ? '' : "\r\n ") . $cur;
                $cur = '';
                $limit = 74;
            }
            $cur .= $ch;
        }
        return $out . ($cur === '' ? '' : ($out === '' ? '' : "\r\n ") . $cur);
    }
}
