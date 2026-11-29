<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\BusinessRuleException;
use App\Core\ForbiddenException;
use App\Core\NotFoundException;
use App\Core\ValidationException;
use App\Modules\Deadlines\CalendarExport;
use App\Modules\Personal\PersonalService;
use Tests\Support\TestApp;
use Tests\TestCase;

final class PersonalFeaturesTest extends TestCase
{
    private TestApp $app;
    private int $tenant;

    public function setUp(): void
    {
        $this->app = new TestApp($this->db);
        $this->tenant = $this->app->fx->tenant();
    }

    public function tearDown(): void
    {
        $this->app->cleanup();
    }

    // ---- Favoriten

    public function testFavoriteToggleListAndSearchFilter(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $a = $this->app->contracts->create($mgr, $this->app->contractInput(['title' => 'Alpha']));
        $b = $this->app->contracts->create($mgr, $this->app->contractInput(['title' => 'Beta']));
        $this->assertTrue($this->app->personal->toggleFavorite($mgr, $a));
        $this->assertTrue($this->app->personal->isFavorite($mgr, $a));
        $this->assertFalse($this->app->personal->isFavorite($mgr, $b));
        $favs = $this->app->personal->favorites($mgr);
        $this->assertSame(1, count($favs));
        $this->assertSame($a, (int) $favs[0]['id']);
        $only = $this->app->search->search($mgr, ['fav' => '1']);
        $this->assertSame(1, $only['total']);
        $all = $this->app->search->search($mgr, []);
        $flags = array_column($all['rows'], 'is_fav', 'id');
        $this->assertSame(1, (int) $flags[$a]);
        $this->assertSame(0, (int) $flags[$b]);
        $this->assertFalse($this->app->personal->toggleFavorite($mgr, $a));
        $this->assertSame([], $this->app->personal->favorites($mgr));
    }

    public function testFavoritesArePerUserAndRespectVisibility(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $other = $this->app->actor($this->tenant, 'contract_manager');
        $c = $this->app->contracts->create($mgr, $this->app->contractInput());
        $this->app->personal->toggleFavorite($mgr, $c);
        $this->assertFalse($this->app->personal->isFavorite($other, $c), 'Favoriten gehören dem einzelnen Benutzer');
        // Ein Leser ohne Zugriff auf den fremden Vertrag darf ihn nicht favorisieren (und nichts erfahren).
        $reader = $this->app->actor($this->tenant, 'reader');
        $hidden = false;
        try {
            $this->app->personal->toggleFavorite($reader, $c);
        } catch (ForbiddenException | NotFoundException) {
            $hidden = true;
        }
        $this->assertTrue($hidden, 'Ohne Sichtrecht nicht favorisierbar');
        // Anderer Mandant: nicht auffindbar bzw. verboten
        $t2 = $this->app->fx->tenant('Fremd AG');
        $foreign = $this->app->actor($t2, 'contract_manager');
        $threw = false;
        try {
            $this->app->personal->toggleFavorite($foreign, $c);
        } catch (ForbiddenException | NotFoundException) {
            $threw = true;
        }
        $this->assertTrue($threw);
    }

    public function testFavoriteDisappearsWhenAccessIsLost(): void
    {
        $owner = $this->app->actor($this->tenant, 'contract_manager');
        $c = $this->app->contracts->create($owner, $this->app->contractInput());
        $this->app->personal->toggleFavorite($owner, $c);
        $this->db->run('UPDATE contracts SET owner_user_id = ?, department_id = NULL WHERE id = ?', [$this->app->fx->user(), $c]);
        $reader = $this->app->actor($this->tenant, 'reader');
        $this->db->run('INSERT INTO contract_favorites (user_id, tenant_id, contract_id) VALUES (?,?,?)', [$reader->userId, $this->tenant, $c]);
        $this->assertSame([], $this->app->personal->favorites($reader), 'Unsichtbare Verträge erscheinen nicht in der Merkliste');
    }

    public function testExternalUsersHaveNoPersonalFeatures(): void
    {
        $ext = $this->app->externalUser($this->tenant, 'external_party');
        $p = $ext['principal'];
        $this->assertThrows(ForbiddenException::class, fn () => $this->app->personal->favorites($p));
        $this->assertThrows(ForbiddenException::class, fn () => $this->app->personal->views($p));
    }

    // ---- Gespeicherte Ansichten

    public function testSavedViewLifecycleAndCleaning(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $id = $this->app->personal->saveView($mgr, '  Aktive   Verträge ', ['status' => 'active', 'evil' => 'x', 'q' => 'Miete', 'tag' => ['a']]);
        $views = $this->app->personal->views($mgr);
        $this->assertSame(1, count($views));
        $this->assertSame('Aktive Verträge', $views[0]['name']);
        $this->assertSame(['q' => 'Miete', 'status' => 'active'], array_intersect_key($views[0]['filter'], ['q' => 1, 'status' => 1]));
        $this->assertTrue(!isset($views[0]['filter']['evil']) && !isset($views[0]['filter']['tag']));
        // Gleicher Name überschreibt
        $this->assertSame($id, $this->app->personal->saveView($mgr, 'Aktive Verträge', ['status' => 'draft']));
        $this->assertSame('draft', $this->app->personal->views($mgr)[0]['filter']['status']);
        $other = $this->app->actor($this->tenant, 'contract_manager');
        $this->assertThrows(NotFoundException::class, fn () => $this->app->personal->deleteView($other, $id));
        $this->app->personal->deleteView($mgr, $id);
        $this->assertSame([], $this->app->personal->views($mgr));
    }

    public function testSavedViewValidationAndLimit(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $this->assertThrows(ValidationException::class, fn () => $this->app->personal->saveView($mgr, '', ['q' => 'x']));
        $this->assertThrows(ValidationException::class, fn () => $this->app->personal->saveView($mgr, 'Leer', ['sort' => 'title']), 'ohne Filter nichts zu speichern');
        for ($i = 1; $i <= PersonalService::MAX_VIEWS; $i++) {
            $this->app->personal->saveView($mgr, 'V' . $i, ['q' => 'x' . $i]);
        }
        $this->assertThrows(BusinessRuleException::class, fn () => $this->app->personal->saveView($mgr, 'Zu viel', ['q' => 'y']));
        $this->app->personal->saveView($mgr, 'V1', ['q' => 'neu']); // Überschreiben bleibt erlaubt
        $this->assertSame(PersonalService::MAX_VIEWS, count($this->app->personal->views($mgr)));
    }

    // ---- Duplizieren

    public function testDuplicateCopiesTermsTextPartiesAndTagsButNotDatesOrApprovals(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $cp = $this->app->fx->counterparty($this->tenant, 'Gegenpartei AG');
        $this->db->run('UPDATE counterparties SET linked_tenant_id = ? WHERE id = ?', [$this->app->fx->tenant('Partner AG'), $cp]);
        $src = $this->app->contracts->create($mgr, $this->app->contractInput(['tags' => ['miete', 'bern'], 'governing_law' => 'Schweizer Recht']));
        $this->app->contracts->saveBody($mgr, $src, '<p>Originaltext</p>');
        $this->db->run("INSERT INTO contract_parties (tenant_id, contract_id, counterparty_id, role_label, must_sign, sign_order) VALUES (?,?,?,'Kunde',1,1)", [$this->tenant, $src, $cp]);
        $new = $this->app->contracts->duplicate($mgr, $src);
        $this->assertTrue($new !== $src);
        $c = $this->app->contracts->get($mgr, $new);
        $this->assertSame('Kopie von Dienstleistungsvertrag Muster', $c['title']);
        $this->assertSame('draft', $c['status']);
        $this->assertNull($c['start_date']);
        $this->assertNull($c['end_date']);
        $this->assertSame('Schweizer Recht', $c['governing_law']);
        $this->assertSame(90, (int) $c['notice_period_days']);
        $this->assertSame(['bern', 'miete'], $c['tags']);
        $this->assertSame(1, count($c['parties']));
        $this->assertSame($mgr->userId, (int) $c['owner_user_id']);
        $this->assertContains('Originaltext', (string) $this->db->value('SELECT body_html FROM contract_versions WHERE id = ?', [(int) $c['current_version_id']]));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM approvals WHERE contract_id = ?', [$new]));
        $this->assertTrue($this->db->value("SELECT event_id FROM audit_events WHERE action = 'contract.duplicated' ORDER BY seq DESC LIMIT 1") !== null);
    }

    public function testDuplicateRequiresCreateRightAndVisibility(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $c = $this->app->contracts->create($mgr, $this->app->contractInput());
        $reader = $this->app->actor($this->tenant, 'reader');
        $this->assertThrows(ForbiddenException::class, fn () => $this->app->contracts->duplicate($reader, $c), 'Leser dürfen nicht kopieren (kein Recht zum Anlegen)');
        $t2 = $this->app->fx->tenant('Fremd AG');
        $foreign = $this->app->actor($t2, 'contract_manager');
        $threw = false;
        try {
            $this->app->contracts->duplicate($foreign, $c);
        } catch (ForbiddenException | NotFoundException) {
            $threw = true;
        }
        $this->assertTrue($threw);
    }

    // ---- Kalenderexport

    public function testCalendarBuildEscapesFoldsAndFormats(): void
    {
        $rows = [[
            'id' => 7, 'kind' => 'notice', 'due_date' => '2026-12-01', 'label' => 'Kündigung; bis spätestens, sonst Verlängerung',
            'remind_days_before' => '[30,7]', 'contract_id' => 5, 'contract_number' => 'V-2026-000005', 'title' => "Titel mit\nZeilenumbruch und einem sehr langen Text, der die Zeilenlänge von fünfundsiebzig Oktetten deutlich überschreitet",
        ]];
        $ics = CalendarExport::build($rows, 'https://vertraege.example.ch/', new \DateTimeImmutable('2026-06-15 12:00:00', new \DateTimeZone('UTC')));
        $this->assertTrue(str_starts_with($ics, "BEGIN:VCALENDAR\r\n") && str_ends_with($ics, "END:VCALENDAR\r\n"));
        $this->assertContains('UID:deadline-7@vertraege.example.ch', $ics);
        $this->assertContains('DTSTART;VALUE=DATE:20261201', $ics);
        $this->assertContains('DTEND;VALUE=DATE:20261202', $ics);
        $this->assertContains('Kündigungsfrist: Kündigung\; bis spätestens\\, sonst', $ics);
        $this->assertContains('TRIGGER:-P30D', $ics);
        $this->assertContains('URL:https://vertraege.example.ch/vertraege/5', $ics);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertTrue(strlen($line) <= 75, 'Zeile zu lang: ' . $line);
        }
        $this->assertTrue(!str_contains($ics, "\nZeilenumbruch") || str_contains($ics, '\\nZeilenumbruch'), 'Zeilenumbrüche werden maskiert');
    }

    public function testCalendarExportOnlyContainsVisibleOpenDeadlines(): void
    {
        $mgr = $this->app->actor($this->tenant, 'contract_manager');
        $mine = $this->app->contracts->create($mgr, $this->app->contractInput());
        $this->db->run("INSERT INTO contract_deadlines (tenant_id, contract_id, kind, due_date, label, remind_days_before, status) VALUES (?,?,'custom','2026-08-01','Eigene Frist','[7]','open')", [$this->tenant, $mine]);
        $this->db->run("INSERT INTO contract_deadlines (tenant_id, contract_id, kind, due_date, label, remind_days_before, status) VALUES (?,?,'custom','2026-08-02','Erledigte Frist','[7]','done')", [$this->tenant, $mine]);
        $foreignMgr = $this->app->actor($this->app->fx->tenant('Fremd AG'), 'contract_manager');
        $theirs = $this->app->contracts->create($foreignMgr, $this->app->contractInput());
        $this->db->run("INSERT INTO contract_deadlines (tenant_id, contract_id, kind, due_date, label, remind_days_before, status) VALUES ((SELECT tenant_id FROM contracts WHERE id = ?),?,'custom','2026-08-03','Fremde Frist','[7]','open')", [$theirs, $theirs]);
        $ics = $this->app->calendar->export($mgr, null, 'https://t.invalid');
        $this->assertContains('Eigene Frist', $ics);
        $this->assertTrue(!str_contains($ics, 'Erledigte Frist'));
        $this->assertTrue(!str_contains($ics, 'Fremde Frist'));
        $one = $this->app->calendar->export($mgr, $mine, 'https://t.invalid');
        $this->assertContains('Eigene Frist', $one);
        $ext = $this->app->externalUser($this->tenant, 'external_party');
        $this->assertThrows(ForbiddenException::class, fn () => $this->app->calendar->export($ext['principal'], null, 'https://t.invalid'));
    }
}
