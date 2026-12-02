# Installation des CryptoDAX-Zahlungsgateways in WHMCS

[English](INSTALL.md) · **Deutsch** · [العربية](INSTALL.ar.md)

Diese Anleitung beschreibt die Installation und Einrichtung des CryptoDAX-Krypto-Zahlungsmoduls (Version 1.3.1) in WHMCS. Die Screenshots stammen aus einer echten WHMCS-Installation; wichtige Bereiche sind rot umrahmt.

## Voraussetzungen

| Punkt | Wert |
| --- | --- |
| WHMCS | 8.x oder 9.x (getestet mit 9.1.2) |
| PHP | 7.4 oder neuer, mit der cURL-Erweiterung |
| Modulcode | Aktuelle Version unter [github.com/Crypto-DAX/cryptodax-whmcs](https://github.com/Crypto-DAX/cryptodax-whmcs) |
| CryptoDAX-Konto | Kostenlos, ohne KYC: [pay.cryptodax.io/register](https://pay.cryptodax.io/register) |
| API-Schlüssel | Im CryptoDAX-Dashboard unter **Profile → API Key** erstellen. Er beginnt mit `CD` und wird nur einmal angezeigt. |
| WHMCS-Cron | Läuft alle 5 Minuten (Schritt 5) |

## Schritt 1: Dateien auf den Server hochladen

Laden Sie die aktuelle Version von [github.com/Crypto-DAX/cryptodax-whmcs](https://github.com/Crypto-DAX/cryptodax-whmcs) herunter: Klicken Sie auf der Repository-Seite auf **Code → Download ZIP** oder führen Sie auf dem Server `git clone https://github.com/Crypto-DAX/cryptodax-whmcs.git` aus. Laden Sie nur die Ordner `modules` und `includes` in das WHMCS-Stammverzeichnis hoch, also den Ordner, in dem `init.php` und `configuration.php` liegen. Die Ordner `docker` und `tests` dienen der Entwicklung und werden auf dem Server nicht benötigt. Die hochgeladenen Ordner werden mit den vorhandenen zusammengeführt und ersetzen keine WHMCS-Datei.

| Datei oder Ordner | Ziel auf dem Server | Zweck |
| --- | --- | --- |
| `cryptodax.php` | `modules/gateways/` | Das Gateway selbst |
| `callback/cryptodax.php` | `modules/gateways/callback/` | Webhook und Rücksprung-URL für Kunden |
| Ordner `cryptodax/` | `modules/gateways/cryptodax/` | Bibliothek, API-Check-Seite, Logo, `whmcs.json` |
| `hooks/cryptodax.php` | `includes/hooks/` | Prüft unbezahlte Rechnungen bei jedem Cron-Lauf erneut |

Die Bibliotheksdateien müssen in `modules/gateways/cryptodax/` bleiben. WHMCS behandelt jede PHP-Datei, die direkt in `modules/gateways/` liegt, als Gateway.

![Ordnerstruktur nach dem Hochladen](images/01-folder-tree.jpg)

*Die grünen Dateien sind die, die Sie aus dem GitHub-Repository hochladen.*

## Schritt 2: Modul aktivieren

Seit WHMCS 8 werden Gateways über **Apps & Integrations** aktiviert. Solange kein Gateway aktiv ist, zeigt die Seite **Payment Gateways** nur „No Payment Gateways Active“.

![Seite Payment Gateways vor der Aktivierung](images/02-no-gateways.jpg)

1. Öffnen Sie **System Settings → Apps & Integrations**.
2. Geben Sie oben rechts im Suchfeld `CryptoDAX` ein. Die Karte **CryptoDAX** erscheint mit einer Kurzbeschreibung und der Kategorie PAYMENTS.
3. Klicken Sie auf die Karte und im geöffneten Fenster auf **Activate**.
4. Nach der Aktivierung wird die Schaltfläche zu **Manage**; sie führt zu den Gateway-Einstellungen.

![Suche nach „Apps“ in den System Settings](images/03-settings-apps.jpg)

*Suchen Sie in den System Settings nach „Apps“ und öffnen Sie die Karte Apps & Integrations.*

![Schraubenschlüssel-Menü und Apps & Integrations](images/04-wrench-menu.png)

*Abkürzung: Schraubenschlüssel-Symbol oben rechts → Apps & Integrations.*

![CryptoDAX-Karte vor der Aktivierung](images/05-app-card.jpg)

*Die CryptoDAX-Karte vor der Aktivierung. Danach erscheint darauf das grüne Label Active.*

![Detailfenster mit der Schaltfläche Activate](images/06-activate.jpg)

*Detailfenster: Beschreibung, Funktionen, Version 1.3.1 und die Schaltfläche Activate.*

## Schritt 3: API-Schlüssel und Gateway-Einstellungen

Öffnen Sie **System Settings → Payment Gateways** und dort den Abschnitt **CryptoDAX (Crypto)**. Hierher kommen Sie zurück, wenn Sie später etwas ändern möchten. Nur der API-Schlüssel ist Pflicht; die übrigen Felder haben bereits passende Standardwerte.

| Feld | Eingabe |
| --- | --- |
| Show on Order Form | Angehakt, damit Kunden das Gateway sehen |
| Display Name | Der Name, den Kunden sehen, z. B. `Pay with crypto` |
| API key | Ihr Schlüssel, beginnend mit `CD` |
| Webhook secret | Optional. In Schritt 6 können Sie eines erzeugen. |
| Invoice lifetime | Standard 30 Minuten, mindestens 5 |
| API URL und Checkout URL | Unverändert lassen, außer für die Sandbox |
| Debug log | Nur zur Fehlersuche einschalten |

Klicken Sie auf **Save Changes**. Der Schlüssel wird sofort bei CryptoDAX geprüft. Lehnt CryptoDAX ihn ab, speichert WHMCS nicht und zeigt den Grund an.

![Gateway-Einstellungen nach Activate](images/07-gateway-settings.jpg)

*Nach Activate erscheinen eine Success-Meldung und das Einstellungsformular. API-Schlüssel eingeben und Save Changes klicken.*

Wenn in WHMCS mehr als eine Währung angelegt ist, erscheint in diesem Formular zusätzlich das Feld **Convert To For Processing**. Stellen Sie es auf **USD**, da CryptoDAX-Rechnungen in USD ausgestellt werden. Ist USD Ihre einzige Währung, wird das Feld nicht angezeigt.

## Schritt 4: System URL und Storefront Website

CryptoDAX sendet Webhooks nur an die Domain, die im Dashboard als Storefront Website gespeichert ist. Diese Domain muss mit der System URL in WHMCS übereinstimmen.

1. Öffnen Sie in WHMCS **System Settings → General Settings**, Registerkarte **General**, und prüfen Sie **WHMCS System URL**. Es muss die vollständige WHMCS-Adresse mit https sein, z. B. `https://your-whmcs.com/`.
2. Öffnen Sie im CryptoDAX-Dashboard **Profile → Business Information** und tragen Sie unter **Storefront Website** die WHMCS-Adresse ein, z. B. `https://your-whmcs.com`. Die Domain muss exakt mit der System URL übereinstimmen, auch beim `www`.
3. Setzen Sie auf derselben Seite **Company Name** auf Ihren echten Firmennamen. Er erscheint auf der CryptoDAX-Zahlungsseite (z. B. „Invoice #42 at Company Name“).

![Feld WHMCS System URL](images/08-system-url.jpg)

*Das Feld WHMCS System URL in den General Settings.*

## Schritt 5: Cron einrichten

Wenn der Cron noch nie gelaufen ist, zeigt **System Settings → Automation Settings** „Error“ und „Last Cron Invocation: Never“. Ohne Cron bleibt eine bezahlte Rechnung auf Unpaid, falls ihr Webhook nicht ankommt, und auch die eigenen Aufgaben von WHMCS (Rechnungserstellung, Sperrungen) laufen nicht.

![Cron-Status in den Automation Settings](images/09-cron-status.jpg)

*Cron ist nie gelaufen: Error und Last Cron Invocation: Never.*

Öffnen Sie in cPanel **Cron Jobs** (oder führen Sie auf dem Server `crontab -e` aus) und fügen Sie hinzu:

```bash
*/5 * * * * php -q /path/to/whmcs/crons/cron.php
```

Ersetzen Sie `/path/to/whmcs` durch den tatsächlichen WHMCS-Pfad, z. B. `/home/USER/public_html`. Den genauen Pfad zeigen Ihr Hoster oder der cPanel-Dateimanager. Nach 5 bis 10 Minuten sollte Last Cron Invocation den Zeitpunkt des Laufs anzeigen.

## Schritt 6: API-Check und Testrechnung

Die API-Check-Seite prüft alle vorherigen Schritte auf einmal. Öffnen Sie sie über **Open API check** in den Gateway-Einstellungen oder direkt unter `https://your-whmcs.com/modules/gateways/cryptodax/check.php`. Die Seite öffnet sich nur für angemeldete Administratoren.

![API-Check-Seite](images/10-api-check.jpg)

*Die Schaltfläche Run API check.*

1. Klicken Sie auf **Run API check**. Die Prüfung liest nur und erstellt keine Rechnung.
2. Alle Zeilen sollten ein grünes ✔ zeigen. Zeilen mit ℹ sind nur Hinweise.
3. Für eine eindeutige Bestätigung klicken Sie auf **Create test invoice (1 USD)**. Es wird eine echte Rechnung über 1 USD erstellt, die nach 5 Minuten abläuft. Es fließt kein Geld, solange niemand sie bezahlt.
4. Das Webhook-Secret ist optional. Klicken Sie dazu unter **Webhook secret generator** auf Generate und speichern Sie den Wert sowohl im CryptoDAX-Dashboard als auch im Feld Webhook secret des Gateways.

Mit gültigem Schlüssel und korrekten Einstellungen sieht das Ergebnis wie im Screenshot aus: 7 bestanden, keine Fehler. Die Warnung „Background check“ bleibt, bis der Cron läuft (Schritt 5). Zeigt eine Zeile ✖, sagt Ihnen die Tabelle unten, zu welchem Schritt Sie zurückkehren sollten.

![API-Check-Ergebnis mit gültigem Schlüssel](images/11-api-check-result.jpg)

*API-Schlüssel und Domain sind in diesem Screenshot ausgeblendet.*

| Fehlgeschlagene Zeile | Was zu tun ist |
| --- | --- |
| API key oder Key permissions | Gültigen Schlüssel eingeben und speichern (Schritt 3) |
| Client area | Behoben, sobald ein gültiger Schlüssel gespeichert ist |
| Currency | Convert To For Processing auf USD setzen (Schritt 3) |
| Webhook URL | Callback-Pfad in Cloudflare und Firewall ausnehmen (Fehlerbehebung) |
| Background check | Cron einrichten (Schritt 5) |

## Schritt 7: Testkauf

Legen Sie zum Testen unter **System Settings → Products/Services** eine Produktgruppe **Test** an, in der nur das CryptoDAX-Gateway aktiviert ist, sowie ein Produkt **CryptoDAX Test** mit einem einmaligen Preis von 1 USD. Ein Testkauf läuft aus Kundensicht dann so ab:

1. Der Kunde meldet sich an, öffnet den Shop (`index.php?rp=/store/test`) und klickt auf **Order Now**.

![Produkt CryptoDAX Test im Shop](images/12-store.jpg)

2. Im Warenkorb klickt der Kunde auf **Checkout**.

![Warenkorb und Schaltfläche Checkout](images/13-cart.jpg)

3. Auf der Checkout-Seite ist **CryptoDAX (Crypto)** als Zahlungsart ausgewählt. Der Kunde klickt auf **Complete Order**.

![Checkout-Seite mit CryptoDAX als Zahlungsart](images/14-checkout.jpg)

*Kontodaten und IP-Adresse des Kunden sind in diesem Screenshot ausgeblendet.*

4. WHMCS erstellt die Rechnung und leitet den Kunden automatisch zum Gateway weiter. Falls die Weiterleitung nicht erfolgt, gibt es die Schaltfläche **Pay Now**.

![Automatische Weiterleitung mit Pay-Now-Schaltfläche](images/15-redirect.jpg)

5. Die CryptoDAX-Zahlungsseite öffnet sich: Betrag 1,00 USD, ein 30-Minuten-Countdown und die Liste der Coins und Netzwerke. Der Kunde wählt einen Coin und bezahlt.

![CryptoDAX-Zahlungsseite](images/16-cryptodax-checkout.jpg)

6. Nach der Zahlung zeigt CryptoDAX **Payment complete** und leitet den Kunden nach wenigen Sekunden zurück zum Shop. In diesem Test wurden 0,001666 BNB im BSC-Netzwerk bezahlt, Bestellreferenz WH5A1 (Rechnung 5, erster Versuch).

![Payment complete bei CryptoDAX](images/17-payment-complete.jpg)

7. Die Rechnung in WHMCS wird automatisch auf **PAID** gesetzt. Der Transaktions-Hash steht im Ledger als Reference, der Saldo ist null.

![Bezahlte Rechnung mit Transaktions-Hash im Ledger](images/18-invoice-paid.jpg)

*Kundendaten und Adresse sind ausgeblendet.*

8. Im Adminbereich zeigt **Billing → Gateway Log** die Zahlung mit Rechnungsnummer, CryptoDAX-Rechnungs-ID, Bestellreferenz, Status paid, Transaktions-Hash und dem Ergebnis **Success**.

![Success-Eintrag im Gateway Log](images/19-gateway-log.jpg)

Testergebnis: Der gesamte Ablauf von der Bestellung bis zur als Paid markierten Rechnung hat unter WHMCS 9.1.2 ohne manuellen Eingriff funktioniert.

## Fehlerbehebung

| Problem | Lösung |
| --- | --- |
| Das Modul erscheint nicht in Apps & Integrations | Prüfen Sie, dass `cryptodax.php` direkt in `modules/gateways/` liegt und nicht in einem Unterordner. |
| Beim Speichern erscheint „CryptoDAX rejected this API key“ | Kopieren Sie den vollständigen Schlüssel erneut. Er braucht die Berechtigung invoices und muss zur API URL passen (live oder Sandbox). |
| Kunden sehen „temporarily unavailable“ statt der Schaltfläche | Der Schlüssel ist leer oder wurde abgelehnt. Speichern Sie einen gültigen Schlüssel. |
| Kunden sehen „only available for USD“ | Setzen Sie Convert To For Processing auf USD. |
| Bezahlt, aber die Rechnung bleibt Unpaid | Prüfen Sie die Storefront Website (Schritt 4) und ob der Cron läuft (Schritt 5). Der Grund steht in **Billing → Gateway Log**. |
| Gateway Log meldet „Amount below invoice“ oder „Reference mismatch“ | Die Zahlung wurde bewusst nicht verbucht. Prüfen Sie sie im CryptoDAX-Dashboard und entscheiden Sie manuell. |
| Webhooks werden mit „bad signature“ abgelehnt | Das Webhook-Secret muss in WHMCS und im CryptoDAX-Dashboard identisch sein. |
| Webhook URL zeigt im API-Check ✖ | Cloudflare, eine Firewall oder ein Cache fängt vermutlich `modules/gateways/callback/` ab. Nehmen Sie diesen Pfad von deren Regeln aus. |

Für mehr Details schalten Sie in den Gateway-Einstellungen Debug log ein und öffnen **Utilities → Logs → Module Log**. API-Schlüssel werden im Log maskiert.
