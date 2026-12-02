<?php

namespace App\Services\Qm;

use App\Services\TenantService;
use App\Support\TenantProfile;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class WachbuchTagesberichtPdf
{
    /** Short factual summary for the report header; never infer facts that are not in the snapshot. */
    public static function zusammenfassung(array $daten, bool $kunde = false): string
    {
        $parts = [];
        if (!empty($daten['durchgehend_bewacht'])) {
            $parts[] = !empty($daten['deckung']['lueckenlos'])
                ? 'Das Objekt war im gesamten Berichtszeitraum nachweislich besetzt.'
                : 'Eine lückenlose Besetzung ist nicht nachgewiesen.';
        } else {
            $parts[] = 'Eine durchgehende Bewachung war für diesen Berichtszeitraum nicht vereinbart.';
        }

        $besucher = collect($daten['besucher'] ?? []);
        if ($besucher->isNotEmpty()) {
            $n = $besucher->count();
            $parts[] = $n === 1 ? 'Ein Besucher wurde registriert.' : $n . ' Besucher wurden registriert.';
            if ($besucher->every(fn ($b) => ($b['angemeldet'] ?? null) === true)) {
                $parts[] = 'Alle Besucher waren angemeldet.';
            }
            if (!$kunde && $besucher->every(fn ($b) => ($b['ausweis_geprueft'] ?? null) === true)) {
                $parts[] = 'Die Ausweiskontrolle ist bei allen Besuchern dokumentiert.';
            }
        }

        $lieferungen = collect($daten['lieferungen'] ?? []);
        if ($lieferungen->isNotEmpty()) {
            $n = $lieferungen->count();
            $parts[] = $n === 1
                ? 'Eine Lieferung bzw. eine Fremdfirma wurde dokumentiert.'
                : $n . ' Lieferungen bzw. Fremdfirmen wurden dokumentiert.';
            if (!$kunde && $lieferungen->every(fn ($l) => !empty($l['freigabe_bestaetigt']))) {
                $parts[] = 'Die erforderlichen Freigaben sind erfasst.';
            }
        }

        $schluessel = collect($daten['schluessel'] ?? []);
        if ($schluessel->isNotEmpty()) {
            if (!empty($daten['schluessel_vollstaendig'])) {
                $parts[] = 'Alle registrierten Schlüssel waren zum Tagesende wieder im geprüften Bestand.';
            } else {
                $ausgegeben = $schluessel->filter(fn ($k) => !empty($k['ausgegeben']))->count();
                $parts[] = $ausgegeben
                    ? ($ausgegeben === 1 ? 'Ein Schlüssel war zum Tagesende noch ausgegeben.' : $ausgegeben . ' Schlüssel waren zum Tagesende noch ausgegeben.')
                    : 'Der Schlüsselbestand ist nicht vollständig nachgewiesen.';
            }
        }

        $vorkommnisse = collect($daten['vorkommnisse'] ?? []);
        if ($vorkommnisse->isEmpty()) {
            $parts[] = 'Es wurden keine Vorkommnisse oder Alarme dokumentiert.';
        } else {
            $n = $vorkommnisse->count();
            $parts[] = $n === 1 ? 'Ein Vorkommnis bzw. Alarm wurde dokumentiert.' : $n . ' Vorkommnisse bzw. Alarme wurden dokumentiert.';
            $first = $vorkommnisse->first();
            $text = trim((string) preg_replace('/\s+/', ' ', (string) ($first['text'] ?? '')));
            if ($text !== '') {
                $parts[] = 'Erstes dokumentiertes Ereignis: '
                    . \Carbon\Carbon::parse($first['zeit'])->setTimezone('Europe/Berlin')->format('H:i') . ' Uhr – '
                    . mb_strimwidth($text, 0, 150, '…');
            }
        }

        if (!$kunde && !empty($daten['pruefung'])) {
            $parts[] = 'Abweichungen und fehlende Nachweise sind im Prüfprotokoll aufgeführt.';
        }
        return implode(' ', $parts);
    }

    public static function download(string $objId, string $datum, bool $kunde, ?object $version = null)
    {
        $tenant = TenantService::assertActive();
        if ($kunde && !$version) abort(404);
        $daten = $version ? WachbuchTagesbericht::snapshot($version) : WachbuchTagesbericht::entwurf($objId, $datum);
        if ($daten['obj_id'] !== $objId || $daten['datum'] !== $datum) abort(404);
        if ($kunde) $daten = WachbuchTagesbericht::kundenSicht($daten);

        $settings = WachbuchPdf::pdfSettings();
        $company = [
            'address' => $tenant->company_address ?? '', 'zip' => $tenant->company_zip ?? '',
            'city' => $tenant->company_city ?? '', 'phone' => $tenant->company_phone ?? '',
            'email' => $tenant->company_email ?? '', 'website' => $tenant->website ?? '',
            'register' => $tenant->handelsregister_nr ?? '', 'ust_id' => $tenant->ust_id ?? '',
            'bank' => $tenant->bank_name ?? '', 'iban' => $tenant->iban ?? '',
        ];
        $logo = null;
        if (empty($settings['hide_logo']) && !empty($tenant->logo_path)) {
            $full = storage_path('app/public/' . $tenant->logo_path);
            $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
            if (is_file($full) && in_array($ext, ['png', 'jpg', 'jpeg', 'gif'], true)) {
                $logo = 'data:image/' . ($ext === 'jpg' ? 'jpeg' : $ext) . ';base64,' . base64_encode(file_get_contents($full));
            }
        }

        $fotos = [];
        $fotoIds = collect($daten['eintraege'])->pluck('id')->all();
        $rows = $fotoIds ? \App\Support\Qm\Qm::t('qm_wb_fotos')->whereIn('eintrag_id', $fotoIds)->orderBy('id')->get() : collect();
        if ($version) {
            // An approved report is a frozen snapshot: only the photo ids the
            // snapshot itself recorded may be rendered. Evidence added to the
            // live database after the release must never retroactively appear
            // in a document the signatory already approved and sent out.
            $snapshotIds = collect($daten['eintraege'])->flatMap(fn ($e) => collect($e['fotos'] ?? [])->pluck('id'))->map(fn ($x) => (int) $x)->all();
            $rows = $rows->filter(fn ($f) => in_array((int) $f->id, $snapshotIds, true))->values();
        }
        $gezeigt = 0;
        foreach ($rows as $f) {
            if ($gezeigt >= WachbuchPdf::MAX_FOTOS) break;
            if (!Storage::disk('local')->exists($f->pfad)) continue;
            $fotos[$f->eintrag_id][] = 'data:image/jpeg;base64,' . base64_encode(Storage::disk('local')->get($f->pfad));
            $gezeigt++;
        }

        $label = TenantProfile::objektbuchLabel($tenant);
        $pdf = Pdf::loadView('pdf.wachbuch-tagesbericht', [
            'daten' => $daten, 'kunde' => $kunde, 'version' => $version,
            'label' => $label, 'logo' => $logo, 'settings' => $settings, 'company' => $company,
            'fotos' => $fotos, 'fotosNichtGezeigt' => max(0, $rows->count() - $gezeigt),
            'zusammenfassung' => self::zusammenfassung($daten, $kunde),
        ])->setPaper('A4', 'portrait');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(476, 818, 'Seite {PAGE_NUM} von {PAGE_COUNT}', $font, 7, [0.40, 0.45, 0.50]);

        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $label . '_' . $daten['objektname'])
            . '_' . $datum . ($version ? '_v' . $version->version : '_Entwurf') . '.pdf';
        return $pdf->download($name);
    }
}
