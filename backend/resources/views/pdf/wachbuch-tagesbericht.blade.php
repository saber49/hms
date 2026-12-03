@php
    $primary = $settings['primary_color'] ?? '#172b42';
    $accent = $settings['accent_color'] ?? '#e8762d';
    $font = $settings['font_family'] ?? 'DejaVu Sans, sans-serif';
    $fontSize = ['small' => '8px', 'medium' => '8.7px', 'large' => '10px'][$settings['font_size'] ?? 'medium'] ?? '8.7px';
    $striped = ($settings['table_style'] ?? 'striped') === 'striped';
    $zeit = fn ($v) => $v ? \Carbon\Carbon::parse($v)->setTimezone('Europe/Berlin')->format('d.m.Y H:i') : '–';
    $uhr = fn ($v) => $v ? \Carbon\Carbon::parse($v)->setTimezone('Europe/Berlin')->format('H:i') : '–';
    $zahl = fn ($v) => $v === null ? '–' : ($v >= 0 ? '+' : '') . $v . ' Min.';
    $dauer = fn ($v) => $v === null ? '–' : floor($v / 60) . ':' . sprintf('%02d', $v % 60) . ' Std.';
    $no = 'TB-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $daten['obj_id']) . '-'
        . str_replace('-', '', $daten['datum']) . ($version ? '-v' . $version->version : '-ENTWURF');
    $voll = $daten['schluessel_vollstaendig'];
    $erstellt = $version ? $version->freigegeben_am : now();
    $leistung = $daten['leistung'] ?? null;
    $schluesselVorgaenge = collect($daten['eintraege'] ?? [])->where('art', 'schluessel')->count();
    $summary = $daten['zusammenfassung'] ?? ($zusammenfassung ?? \App\Services\Qm\WachbuchTagesbericht::zusammenfassung($daten));
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<title>{{ $label }} · Tagesbericht {{ $no }}</title>
<style>
    @page { margin: 28px 36px 92px 36px; }
    * { box-sizing: border-box; }
    body { font-family: {{ $font }}; font-size: {{ $fontSize }}; color: #263443; line-height: 1.42; }
    .topbar { height: 6px; background: {{ $accent }}; margin: 0 0 12px; }
    .brand { width: 100%; border-collapse: collapse; border-bottom: 1px solid #d9e2ea; }
    .brand td { vertical-align: middle; padding: 0 0 10px; }
    .brand-logo { width: 48px; }
    .logo { max-width: 40px; max-height: 40px; }
    .logo-placeholder { width: 34px; height: 34px; background: {{ $accent }}; color: #fff; text-align: center; line-height: 34px; font-weight: bold; font-size: 10px; border-radius: 7px; }
    .firma { color: {{ $primary }}; font-size: 14px; font-weight: bold; }
    .tagline { color: #728295; font-size: 7.3px; margin-top: 1px; }
    .brand-right { text-align: right; color: {{ $primary }}; font-size: 8px; font-weight: bold; line-height: 1.55; }
    .brand-right span { color: #728295; font-weight: normal; }
    .titleline { width: 100%; border-collapse: collapse; margin: 13px 0 6px; }
    .titleline td { vertical-align: bottom; padding: 0; }
    h1 { color: #1e2d40; font-size: 20px; margin: 0; font-weight: bold; }
    h2 { color: #1e2d40; font-size: 12px; margin: 16px 0 7px; page-break-after: avoid; }
    .pill { display: inline-block; padding: 3px 7px; border-radius: 3px; font-size: 7.2px; font-weight: bold; }
    .pill.ok { color: #176545; background: #e6f4ec; }
    .pill.warn { color: #8a520b; background: #fff1dc; }
    .meta { width: 100%; border-collapse: collapse; margin: 5px 0 12px; }
    .meta td { vertical-align: top; padding: 6px 8px 6px 0; border-top: 1px solid #e0e6ec; }
    .meta .label { width: 82px; color: #718093; font-size: 7.4px; }
    .meta .value { width: 38%; font-weight: 600; }
    .meta .small { font-weight: normal; }
    .draftnote { padding: 6px 8px; background: #fff6e8; border-left: 3px solid #d69542; margin: 5px 0 10px; font-size: 7.8px; color: #6d4a17; }
    .tiles { width: 100%; border-collapse: collapse; margin: 2px 0 10px; }
    .tiles td { width: 33.33%; border: 1px solid #dce4eb; padding: 8px 9px; vertical-align: top; }
    .tile-label { color: #718093; font-size: 7.4px; }
    .tile-value { color: {{ $primary }}; display: block; font-size: 15px; font-weight: bold; margin: 2px 0 1px; }
    .tile-value.ok { color: #178052; }
    .tile-value.bad { color: #a6402c; }
    .tile-sub { color: #728295; font-size: 7px; }
    .summary { background: #eef3f7; padding: 8px 10px; margin: 8px 0 13px; font-size: 8.2px; }
    table.list { width: 100%; border-collapse: collapse; margin: 3px 0 11px; }
    .list thead { display: table-header-group; }
    .list tr { page-break-inside: avoid; }
    .list th { color: #68798d; font-size: 7.1px; font-weight: bold; padding: 3px 5px 6px; text-align: left; border-bottom: 1px solid #cbd5df; }
    .list td { border-bottom: 1px solid #e5ebf0; padding: 5px; vertical-align: top; }
    @if($striped).list tr:nth-child(even) td { background: #f7f9fb; }@endif
    .warning { padding: 7px 9px; background: #fff6e8; border-left: 3px solid #d69542; margin: 6px 0; page-break-inside: avoid; }
    .okbox { padding: 7px 9px; background: #e7f5ed; border-left: 3px solid #2d8a5f; margin: 6px 0; color: #245f47; }
    .keep { page-break-inside: avoid; }
    .ok { color: #186a4a; font-weight: bold; }
    .bad { color: #a6402c; font-weight: bold; }
    .photos img { max-width: 145px; max-height: 95px; margin: 3px 3px 0 0; }
    .small { font-size: 7.3px; color: #68798d; }
    .footer { position: fixed; bottom: -80px; left: 36px; right: 36px; border-top: 1px solid #aebbc8;
        padding-top: 6px; font-size: 6.5px; color: #5f6f7f; line-height: 1.45; }
    .checksum { text-transform: uppercase; letter-spacing: .3px; }
</style>
</head>
<body>
<div class="topbar"></div>
<table class="brand"><tr>
    <td class="brand-logo">
        @if($logo)<img class="logo" src="{{ $logo }}" alt="">@else<div class="logo-placeholder">HMS</div>@endif
    </td>
    <td>
        <div class="firma">{{ $daten['firma'] }}</div>
        <div class="tagline">{{ $label }} · digitaler Nachweis</div>
    </td>
    <td class="brand-right">{{ $label }} · Tagesbericht<br>
        <span>{{ $daten['objektname'] }} · {{ \Carbon\Carbon::parse($daten['datum'])->format('d.m.Y') }} · {{ $no }}</span></td>
</tr></table>

<table class="titleline"><tr>
    <td><h1>{{ $label }} – Tagesbericht</h1></td>
    <td style="text-align:right">
        <span class="pill {{ $version ? 'ok' : 'warn' }}">{{ $version ? 'Freigegeben · Version ' . $version->version : 'ENTWURF · nicht freigegeben' }}</span>
        @if($kunde)<span class="pill ok">Kundenfassung</span>@endif
    </td>
</tr></table>

<table class="meta">
    <tr>
        <td class="label">Objekt</td><td class="value">{{ $daten['objektname'] }}<br><span class="small">{{ $daten['adresse'] }}</span></td>
        <td class="label">Bericht-Nr.</td><td class="value">{{ $no }}</td>
    </tr>
    <tr>
        <td class="label">Kunde</td><td class="value">{{ $daten['kundenname'] }}</td>
        <td class="label">Zeitraum</td><td class="value">{{ $zeit($daten['von']) }} bis {{ $zeit($daten['bis']) }}</td>
    </tr>
    <tr>
        <td class="label">Leistung</td><td class="value">{{ $leistung ?: 'nicht hinterlegt' }}</td>
        <td class="label">Erstellt</td><td class="value">{{ $zeit($erstellt) }}{{ !$version ? ' (Entwurf)' : '' }}</td>
    </tr>
    <tr>
        <td class="label">Dienstanweisung</td>
        <td class="value">{{ !array_key_exists('dienstanweisung', $daten) ? 'nicht ausgewiesen' : (isset($daten['dienstanweisung']) ? 'Version ' . $daten['dienstanweisung']['version'] . ' · gültig ab ' . \Carbon\Carbon::parse($daten['dienstanweisung']['gueltig_ab'])->format('d.m.Y') : 'nicht nachgewiesen') }}</td>
        <td class="label">Gegenzeichnet</td><td class="value">{{ $version ? 'digital freigegeben · ' . $zeit($version->freigegeben_am) : 'ausstehend' }}</td>
    </tr>
</table>

@if(!$version)
<div class="draftnote"><strong>ENTWURF:</strong> Diese Ansicht ist nicht freigegeben und kann sich durch nachgereichte oder berichtigte Einträge noch ändern.</div>
@endif

<h2>Auf einen Blick</h2>
<table class="tiles">
<tr>
    <td><div class="tile-label">Besetzung</div><span class="tile-value {{ !$daten['durchgehend_bewacht'] ? '' : ($daten['deckung']['lueckenlos'] ? 'ok' : 'bad') }}">{{ !$daten['durchgehend_bewacht'] ? 'nicht vereinbart' : ($daten['deckung']['lueckenlos'] ? 'lückenlos' : 'nicht lückenlos') }}</span><span class="tile-sub">aus Check-in/Check-out-Zeiten</span></td>
    <td><div class="tile-label">Wachpersonen</div><span class="tile-value">{{ $daten['wachpersonen'] }}</span><span class="tile-sub">mit Anwesenheitsnachweis</span></td>
    <td><div class="tile-label">Besucher</div><span class="tile-value">{{ count($daten['besucher']) }}</span><span class="tile-sub">registrierte Anmeldungen</span></td>
</tr>
<tr>
    <td><div class="tile-label">Lieferungen / Fremdfirmen</div><span class="tile-value">{{ count($daten['lieferungen']) }}</span><span class="tile-sub">dokumentierte Vorgänge</span></td>
    <td><div class="tile-label">Schlüsselvorgänge</div><span class="tile-value">{{ $schluesselVorgaenge }}</span><span class="tile-sub">{{ $voll ? 'Bestand vollständig nachgewiesen' : 'Bestand nicht vollständig nachgewiesen' }}</span></td>
    <td><div class="tile-label">Vorkommnisse</div><span class="tile-value {{ count($daten['vorkommnisse']) ? 'bad' : 'ok' }}">{{ count($daten['vorkommnisse']) }}</span><span class="tile-sub">im digitalen Wachbuch erfasst</span></td>
</tr>
</table>

@if($summary)<div class="summary"><strong>Zusammenfassung:</strong> {{ $summary }}</div>@endif
@if(!$daten['deckung']['lueckenlos'] && $daten['durchgehend_bewacht'])
    <div class="warning"><strong>Besetzungslücke:</strong> Eine lückenlose Besetzung ist nicht nachgewiesen.
        @foreach($daten['deckung']['luecken'] as $gap) {{ $zeit($gap['von']) }}–{{ $zeit($gap['bis']) }}; @endforeach
    </div>
@endif
@if(!$daten['waechterkontrolle_aktiv'])
    <p class="small">Für dieses Objekt ist keine Wächterkontrolle im System aktiviert. Der Anwesenheitsnachweis beruht auf dokumentierten Zeiterfassungsdaten, nicht auf Kontrollgängen.</p>
@endif

@if(!$kunde)
<div class="{{ count($daten['anwesenheit']) <= 6 ? 'keep' : '' }}">
<h2>Anwesenheit (automatisch aus Check-in und Check-out)</h2>
<table class="list">
    <thead><tr><th>Wachperson</th><th>Schicht (Plan)</th><th>Check-in</th><th>Check-out</th><th>Dauer</th><th>Abweichung</th><th>Dienstanweisung</th></tr></thead>
    <tbody>
    @forelse($daten['anwesenheit'] as $a)
        <tr><td>{{ $a['name'] }}</td><td>{{ $uhr($a['plan_von']) }} – {{ $uhr($a['plan_bis']) }}</td>
            <td>{{ $uhr($a['check_in']) }}</td><td>{{ $uhr($a['check_out']) }}</td>
            <td>{{ $dauer($a['dauer_min']) }}</td>
            <td>{{ $zahl($a['abweichung_in_min']) }} / {{ $zahl($a['abweichung_out_min']) }}</td>
            <td>{{ !empty($a['da']['bestaetigt']) ? 'V' . $a['da']['version'] . ' bestätigt' : 'nicht nachgewiesen' }}</td></tr>
    @empty
        <tr><td colspan="7">Keine Check-in-Daten für dieses Objekt und diesen Zeitraum.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@if(!empty($daten['uebergaben']))
    @foreach(collect($daten['uebergaben'])->take(2) as $e)
        <p class="small">{{ $uhr($e['zeit']) }} Uhr · {{ ($e['details']['vorgang'] ?? '') === 'uebernommen' ? 'Übernahme' : 'Übergabe' }} durch {{ $e['erfasst_von'] }}:
            Schlüssel {{ !empty($e['details']['schluessel_ok']) ? 'vollzählig/geprüft' : 'Abweichung' }},
            Funk {{ !empty($e['details']['funk_ok']) ? 'geprüft' : 'Abweichung' }},
            Objekt {{ !empty($e['details']['objekt_ok']) ? 'ohne dokumentierte Abweichung' : 'Abweichung' }}.</p>
    @endforeach
    @if(count($daten['uebergaben']) > 2)<p class="small">+ {{ count($daten['uebergaben']) - 2 }} weitere Übergaben im chronologischen Wachbuch.</p>@endif
@endif
@endif

<div class="{{ count($daten['vorkommnisse']) <= 6 ? 'keep' : '' }}">
<h2>Vorkommnisse</h2>
@forelse($daten['vorkommnisse'] as $e)
    <div class="warning"><strong>{{ $zeit($e['zeit']) }} · {{ $e['art_label'] }}</strong> — {{ $e['text'] }}</div>
@empty
    <div class="okbox">Keine Vorkommnisse im Berichtszeitraum dokumentiert.</div>
@endforelse
</div>

<div class="{{ count($daten['besucher']) <= 6 ? 'keep' : '' }}">
<h2>Besucher</h2>
@if(!empty($daten['besuchszeit_ende']))
    <p class="small">Besuchszeit endet um {{ $daten['besuchszeit_ende'] }} Uhr. Aussagen beruhen ausschließlich auf erfassten Einträgen.</p>
@endif
<table class="list">
    <thead><tr><th>Zeit</th><th>Name</th><th>Ziel / Zweck</th><th>Angemeldet</th>@if(!$kunde)<th>Ausweis</th>@endif<th>Abgemeldet</th></tr></thead>
    <tbody>
    @forelse($daten['besucher'] as $b)
        <tr><td>{{ $uhr($b['zeit']) }}</td><td>{{ $b['name'] ?: '–' }}</td><td>{{ $b['ziel'] ?: '–' }}</td>
            <td>{{ $b['angemeldet'] === true ? 'ja' : 'nicht bestätigt' }}</td>
            @if(!$kunde)<td>{{ $b['ausweis_geprueft'] === true ? 'geprüft' : 'nicht nachgewiesen' }}</td>@endif
            <td>{{ $uhr($b['gegangen']) }}</td></tr>
    @empty
        <tr><td colspan="{{ $kunde ? 5 : 6 }}">Keine Besucheranmeldung dokumentiert.</td></tr>
    @endforelse
    </tbody>
</table>
</div>

<div class="{{ count($daten['lieferungen']) <= 6 ? 'keep' : '' }}">
<h2>Lieferungen und Fremdfirmen</h2>
<table class="list">
    <thead><tr><th>Zeit</th><th>Firma</th><th>Zweck</th>@if(!$kunde)<th>Freigabe erfasst</th>@endif</tr></thead>
    <tbody>
    @forelse($daten['lieferungen'] as $l)
        <tr><td>{{ $uhr($l['zeit']) }}</td><td>{{ $l['firma'] }}</td><td>{{ $l['zweck'] }}</td>
            @if(!$kunde)<td>{{ !empty($l['freigabe_bestaetigt']) ? ($l['freigabe_name'] ?: 'ja') : 'nicht nachgewiesen' }}</td>@endif</tr>
    @empty
        <tr><td colspan="{{ $kunde ? 3 : 4 }}">Keine Lieferung dokumentiert.</td></tr>
    @endforelse
    </tbody>
</table>
</div>

<div class="{{ count($daten['schluessel']) <= 6 ? 'keep' : '' }}">
<h2>Schlüssel</h2>
<table class="list">
    <thead><tr><th>Kennung</th><th>Bezeichnung</th><th>Bestandsprüfung</th><th>Stand zum Tagesende</th></tr></thead>
    <tbody>
    @forelse($daten['schluessel'] as $k)
        <tr><td>{{ $k['kennung'] }}</td><td>{{ $k['bezeichnung'] }}</td>
            <td>{{ $k['bestand_geprueft'] ? 'vor Tagesbeginn geprüft' : 'nicht nachgewiesen' }}</td>
            <td>{{ !$k['bestand_geprueft'] ? 'unbekannt' : ($k['ausgegeben'] ? 'ausgegeben' : 'vorhanden') }}</td></tr>
    @empty
        <tr><td colspan="4">Kein geprüftes Schlüsselregister für dieses Objekt hinterlegt.</td></tr>
    @endforelse
    </tbody>
</table>
</div>

<h2>Wachbuch chronologisch</h2>
<table class="list">
    <thead><tr><th>Nr.</th><th>Zeit</th><th>Art</th><th>Eintrag</th><th>Erfasst von</th></tr></thead>
    <tbody>
    @forelse($daten['eintraege'] as $e)
        <tr><td>{{ $e['nr'] }}</td><td>{{ $zeit($e['zeit']) }}</td><td>{{ $e['art_label'] }}</td>
            <td>{{ $e['text'] }} @if($e['ort']) · {{ $e['ort'] }} @endif
                @if(!empty($fotos[$e['id']]))
                    <div class="photos">@foreach($fotos[$e['id']] as $foto)<img src="{{ $foto }}" alt="">@endforeach</div>
                @endif</td>
            <td>{{ $e['erfasst_von'] }}</td></tr>
    @empty
        <tr><td colspan="5">Keine Einträge für diesen Tag vorhanden.</td></tr>
    @endforelse
    </tbody>
</table>
@if($fotosNichtGezeigt)<p class="small">+ {{ $fotosNichtGezeigt }} weitere Fotos im System einsehbar.</p>@endif

@if(!$kunde && !empty($daten['pruefung']))
<h2>Prüfprotokoll · Abweichungen</h2>
@foreach($daten['pruefung'] as $issue)<div class="warning">{{ $issue }}</div>@endforeach
@if(!empty($daten['ausnahme']))<p><strong>Begründung zur Freigabe:</strong> {{ $daten['ausnahme'] }}</p>@endif
@elseif($kunde && !empty($daten['pruefung_hinweis']))
<p class="warning">{{ $daten['pruefung_hinweis'] }}</p>
@endif

@if(!empty($daten['blatt_hashes']))
<h2>Integritätsnachweis · Prüfkette</h2>
<table class="list">
    <thead><tr><th>Wachbuchblatt</th><th>Einträge</th><th>Endwert der Prüfkette (SHA-256)</th></tr></thead>
    <tbody>
    @foreach($daten['blatt_hashes'] as $h)
        <tr><td>Blatt #{{ $h['id'] }}</td><td>{{ $h['letzte_nr'] }}</td>
            <td class="checksum">{{ $h['letzter_hash'] ? trim(chunk_split($h['letzter_hash'], 8, ' ')) : '–' }}</td></tr>
    @endforeach
    </tbody>
</table>
<p class="small">Jeder Wachbucheintrag ist mit allen vorherigen Einträgen desselben Blatts kryptografisch verkettet (SHA-256). Die hier ausgewiesenen Endwerte frieren den dokumentierten Stand zum Berichtszeitpunkt ein: veränderte, ergänzte oder entfernte Einträge führen zwingend zu abweichenden Werten und sind so jederzeit nachweisbar. Die Gruppierung der Zeichen dient nur der Lesbarkeit.@if($version) Die Daten-Prüfsumme im Fußbereich bezieht sich auf den vollständigen freigegebenen Berichtsstand.@endif</p>
@endif

<div class="footer">
    {{ $daten['firma'] }} · {{ trim($company['address'] . ', ' . $company['zip'] . ' ' . $company['city'], ', ') }}
    @if($company['phone']) · Tel. {{ $company['phone'] }}@endif
    @if($company['email']) · {{ $company['email'] }}@endif
    @if($company['website']) · {{ $company['website'] }}@endif
    <br>@if($version)Automatisch erstellt aus dem digitalen Wachbuch in Clood-X · revisionssicher gespeichert<br>Daten-Prüfsumme (SHA-256): <span class="checksum">{{ $version->pruefsumme }}</span>@else Automatisch erstellter Entwurf aus dem digitalen Wachbuch in Clood-X · keine endgültige Prüfsumme @endif
    @if($company['register'] || $company['ust_id'])
        <br>@if($company['register'])Handelsregister {{ $company['register'] }}@endif
        @if($company['ust_id']) · USt-ID {{ $company['ust_id'] }}@endif
    @endif
</div>
</body>
</html>
