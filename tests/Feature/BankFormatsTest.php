<?php

namespace Tests\Feature;

use App\Models\MoneyAccount;
use App\Models\MoneyTransaction;
use App\Models\User;
use App\Services\MoneyImportService;
use App\Services\PushService;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Exports CSV et relevés PDF tels que les banques les écrivent : tous doivent donner les mêmes opérations. */
class BankFormatsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> le même contenu (Carrefour −45,20 € ; client Martin +1 200 €) dans chaque format */
    public static function exports(): array
    {
        return [
            'Crédit Agricole : préambule, libellés sur plusieurs lignes' => [mb_convert_encoding("Téléchargement du 30/12/2026;\n\n\nM. DUPONT MATT\nCompte de Dépôt carte n° 12345678901;\nSolde au 30/12/2026 1 234,56 €\n\n\nListe des opérations du compte entre le 01/11/2026 et le 30/12/2026;\n\nDate;Libellé;Débit euros;Crédit euros;\n29/12/2026;\"PAIEMENT PAR CARTE          \nX1234 CARREFOUR PARIS 28/12\n\n\";45,20;;\n28/12/2026;\"VIREMENT EN VOTRE FAVEUR    \nCLIENT MARTIN\nFACTURE 12\n\n\";;1 200,00;\n", 'Windows-1252', 'UTF-8')],
            'BNP : sans titres de colonnes, solde sur la première ligne' => [mb_convert_encoding("Compte de chèques;Compte de chèques;****1234;30/12/2026;;1 234,56\n05/10/2026;Achat CB;Paiement;PAIEMENT CB CARREFOUR;-45,20\n07/10/2026;Virement;Virement reçu;VIR SEPA RECU CLIENT MARTIN;1 200,00\n", 'Windows-1252', 'UTF-8')],
            'BNP : avec titres' => [mb_convert_encoding("Date operation;Libelle court;Type operation;Libelle operation;Montant operation en euro\n05/10/2026;Achat CB;Paiement;PAIEMENT CB CARREFOUR;-45,20\n07/10/2026;Virement;Virement reçu;VIR SEPA RECU CLIENT MARTIN;1 200,00\n", 'Windows-1252', 'UTF-8')],
            'Société Générale' => [mb_convert_encoding("=\"0123456789\";01/10/2026;30/12/2026;2;30/12/2026;1234,56 EUR\n\ndate_comptabilisation;libellé_complet_operation;montant_operation;devise;\n05/10/2026;\"CARTE X1234 CARREFOUR 04/10\";-45,20;EUR;\n07/10/2026;\"VIR RECU CLIENT MARTIN\";1200,00;EUR;\n", 'Windows-1252', 'UTF-8')],
            'Banque Populaire' => [mb_convert_encoding("Compte;Date de comptabilisation;Date opération;Libellé;Référence;Date valeur;Montant\n12345;05/10/2026;04/10/2026;CARREFOUR;AB12;05/10/2026;-45,20\n12345;07/10/2026;07/10/2026;CLIENT MARTIN;AB13;07/10/2026;+1200,00\n", 'Windows-1252', 'UTF-8')],
            'Caisse d\'Épargne' => ["Date de comptabilisation;Libelle simplifie;Libelle operation;Reference;Informations complementaires;Type operation;Categorie;Sous categorie;Debit;Credit;Date operation;Date de valeur;Pointage operation\n05/10/2026;CARREFOUR;CB CARREFOUR FACT 041026;ABC;;Carte bancaire;Alimentation;Hyper;-45,20;;04/10/2026;05/10/2026;0\n07/10/2026;CLIENT MARTIN;VIR SEPA CLIENT MARTIN;ABD;;Virement recu;Revenus;Autre;;+1200,00;07/10/2026;07/10/2026;0\n"],
            'Crédit Mutuel, CIC' => [mb_convert_encoding("Date;Date de valeur;Débit;Crédit;Libellé;Solde\n05/10/2026;05/10/2026;-45,2;;PAIEMENT CB CARREFOUR;812,44\n07/10/2026;07/10/2026;;1200;VIR CLIENT MARTIN;2012,44\n", 'Windows-1252', 'UTF-8')],
            'La Banque Postale : montants aussi en francs' => [mb_convert_encoding("Numéro Compte   ;1234567A020\nType         ;CCP\nCompte tenu en  ;euros\nDate            ;30/12/2026\nSolde (EUROS)   ;1234,56\nSolde (FRANCS)  ;8098,18\n\nDate;Libellé;Montant(EUROS);Montant(FRANCS)\n05/10/2026;\"ACHAT CB CARREFOUR 04.10.26\";-45,20;-296,49\n07/10/2026;\"VIREMENT DE CLIENT MARTIN\";1200,00;7871,48\n", 'Windows-1252', 'UTF-8')],
            'LCL : sans titres, solde sur la dernière ligne' => ["05/10/2026;-45,20;Carte;;CB CARREFOUR 04/10/26;0;Divers;\n07/10/2026;1200,00;Virement;;VIR CLIENT MARTIN;0;Divers;\n30/12/2026;1234,56;;;01234 123456A;;;\n"],
            'BoursoBank : titres en anglais collés' => ["dateOp;dateVal;label;category;categoryParent;supplierFound;amount;comment;accountNum;accountLabel;accountbalance\n2026-10-05;2026-10-05;\"CARTE 04/10/26 CARREFOUR CB*1234\";\"Alimentation\";\"Vie quotidienne\";\"carrefour\";-45,20;;00012345;\"BoursoBank\";812.44\n2026-10-07;2026-10-07;\"VIR Client Martin\";\"Virements reçus\";\"Virements reçus\";;\"1 200,00\";;00012345;\"BoursoBank\";2012.44\n"],
            'Revolut en français : date et heure' => ["Type,Produit,Date de début,Date de fin,Description,Montant,Frais,Devise,État,Solde\nPaiement par carte,Actuel,2026-10-05 12:34:56,2026-10-06 08:00:01,Carrefour,-45.20,0.00,EUR,TERMINÉ,812.44\nVirement,Actuel,2026-10-07 09:00:00,2026-10-07 09:00:02,Client Martin,1200.00,0.00,EUR,TERMINÉ,2012.44\n"],
            'Revolut en anglais' => ["Type,Product,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance\nCARD_PAYMENT,Current,2026-10-05 12:34:56,2026-10-06 08:00:01,Carrefour,-45.20,0.00,EUR,COMPLETED,812.44\nTRANSFER,Current,2026-10-07 09:00:00,2026-10-07 09:00:02,Client Martin,1200.00,0.00,EUR,COMPLETED,2012.44\n"],
            'N26' => ["\"Booking Date\",\"Value Date\",\"Partner Name\",\"Partner Iban\",Type,\"Payment Reference\",\"Account Name\",\"Amount (EUR)\",\"Original Amount\",\"Original Currency\",\"Exchange Rate\"\n2026-10-05,2026-10-05,Carrefour,,\"Presentment\",,\"Compte courant\",-45.2,45.20,EUR,1\n2026-10-07,2026-10-07,\"Client Martin\",FR761234,\"Credit Transfer\",\"Facture 12\",\"Compte courant\",1200,,,\n"],
            'Qonto' => ["Statut;Date de la valeur (UTC);Date de l'opération (UTC);Montant total (TTC);Devise;Nom de la contrepartie;Méthode de paiement;Référence\nExécuté;05-10-2026 12:34:56;05-10-2026 12:34:56;-45,20;EUR;Carrefour;Carte;\nExécuté;07-10-2026 08:00:00;07-10-2026 08:00:00;1200,00;EUR;Client Martin;Virement;Facture 12\n"],
            'Wise' => ["TransferWise ID,Date,Amount,Currency,Description,Payment Reference,Running Balance\nCARD-1,05-10-2026,-45.20,EUR,Carrefour,,812.44\nTRANSFER-2,07-10-2026,1200.00,EUR,Client Martin,,2012.44\n"],
            'Nickel' => ["\"Date de l'opération\",\"Type\",\"Libellé\",\"Montant de l'opération (€)\",\"Commentaire\"\n\"05/10/2026 à 12:34\",\"Achat\",\"CARREFOUR\",\"-45,20 €\",\"\"\n\"07/10/2026 à 08:00\",\"Virement\",\"CLIENT MARTIN\",\"+1 200,00 €\",\"\"\n"],
            'PayPal : montant net' => ["\"Date\",\"Heure\",\"Fuseau horaire\",\"Nom\",\"Type\",\"État\",\"Devise\",\"Avant commission\",\"Commission\",\"Net\"\n\"05/10/2026\",\"12:34:56\",\"CEST\",\"Carrefour\",\"Paiement\",\"Terminé\",\"EUR\",\"-45,20\",\"0,00\",\"-45,20\"\n\"07/10/2026\",\"08:00:00\",\"CEST\",\"Client Martin\",\"Paiement reçu\",\"Terminé\",\"EUR\",\"1.200,00\",\"0,00\",\"1.200,00\"\n"],
            'SumUp : entrant, sortant' => ["Date de la transaction,Date de traitement,Libellé de la transaction,Montant entrant,Montant sortant,Solde disponible\n05/10/26,05/10/26,Carrefour,,\"45,20\",\"812,44\"\n07/10/26,07/10/26,Client Martin,\"1200,00\",,\"2012,44\"\n"],
            'Excel « texte Unicode » (UTF-16)' => ["\xFF\xFE".mb_convert_encoding("Date\tLibellé\tMontant\n05/10/2026\tCARREFOUR\t-45,20\n07/10/2026\tCLIENT MARTIN\t1 200,00\n", 'UTF-16LE', 'UTF-8')],
            'Sens dans une colonne à part' => ["Date,Libellé,Montant,Sens\n05/10/2026,CARREFOUR,\"45,20\",D\n07/10/2026,CLIENT MARTIN,\"1 200,00\",C\n"],
            'Dates en lettres, euros devant' => ["\"Date\",\"Description\",\"Debit\",\"Credit\",\"Balance\"\n\"5 oct. 2026\",\"Carrefour\",\"€45.20\",\"\",\"€812.44\"\n\"7 oct. 2026\",\"Client Martin\",\"\",\"€1,200.00\",\"€2,012.44\"\n"],
            'Lignes entières entre guillemets' => ["\"Date;Libellé;Montant\"\n\"05/10/2026;CARREFOUR;-45,20\"\n\"07/10/2026;CLIENT MARTIN;1200,00\"\n"],
            'Dates ISO avec fuseau' => ["date;libelle;montant\n2026-10-05T12:34:56Z;CARREFOUR;-45.2\n2026-10-07T08:00:00.000Z;CLIENT MARTIN;1200\n"],
        ];
    }

    #[DataProvider('exports')]
    public function test_csv_exports_of_each_bank(string $csv): void
    {
        $rows = collect(app(MoneyImportService::class)->parse($csv))->sortBy('amount')->values();
        $this->assertSame([-4520, 120000], $rows->pluck('amount')->all());
        $this->assertContains([$rows[0]['date'], $rows[1]['date']], [['2026-10-05', '2026-10-07'], ['2026-10-04', '2026-10-07'], ['2026-12-29', '2026-12-28']]);
        $this->assertStringContainsStringIgnoringCase('carrefour', $rows[0]['label']);
        $this->assertStringContainsStringIgnoringCase('martin', $rows[1]['label']);
    }

    public function test_csv_details(): void
    {
        $read = fn (string $csv) => app(MoneyImportService::class)->parse($csv);
        // Guillemet oublié dans un libellé : les lignes suivantes ne sont pas perdues.
        $rows = $read("Date;Libellé;Montant\n01/10/2026;\"CB BRICO;-10,00\n02/10/2026;CB LIDL;-20,00\n03/10/2026;VIR MARTIN;30,00\n");
        $this->assertSame([-1000, -2000, 3000], array_column($rows, 'amount'));
        // Opération refusée ou annulée : pas comptée ; frais à part : comptés.
        $rows = $read("Type,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance\nCARD,2026-10-01 10:00:00,,Hotel,-80.00,0.00,EUR,REVERTED,\nCARD,2026-10-02 10:00:00,2026-10-02 11:00:00,Change,-100.00,1.50,EUR,COMPLETED,500.00\n");
        $this->assertSame([-10150], array_column($rows, 'amount'));
        // Aucun signe : le sens vient du libellé, et reste à vérifier dans l'aperçu.
        $rows = $read("Date;Libellé;Montant\n01/10/2026;CB LIDL;20,00\n02/10/2026;VIR SEPA RECU MARTIN;900,00\n03/10/2026;CB TOTAL;50,00\n04/10/2026;PRLV EDF;80,00\n");
        $this->assertSame([-2000, 90000, -5000, -8000], array_column($rows, 'amount'));
        $this->assertTrue($rows[0]['guessed']);
        // Date américaine, montant et solde sans titres.
        $this->assertSame(['2026-10-25', -1250], array_values(array_intersect_key($read("Date,Description,Amount\n10/25/2026,Coffee,-12.50\n")[0], ['date' => 1, 'amount' => 1])));
        $this->assertSame([-1000, 5000, -700], array_column($read("01/10/2026;CB LIDL;-10,00;90,00\n02/10/2026;VIR MARTIN;50,00;140,00\n03/10/2026;CB TOTAL;-7,00;133,00\n"), 'amount'));
    }

    public function test_amounts_with_three_decimals_are_not_thousands(): void
    {
        $read = fn (string $csv) => array_column(app(MoneyImportService::class)->parse($csv), 'amount');
        // Comme l'export qui a posé problème : « -9.690 » = 9,69 €, le montant répété dans le libellé.
        $csv = "Date,Description,Amount,Currency\n02/11/2026,\"*6501, AUCHAN 1093M MARCOUSSIS FRA, -9.69 EUR\",-9.690,EUR\n04/11/2026,\"MATTS COUVERTURE - 000071 / Payment on TID 80111029, 403.10 EUR\",403.100,EUR\n04/11/2026,\"MATTS COUVERTURE - 000071 / Fee, -6.86 EUR\",-6.860,EUR\n";
        $this->assertSame([-969, 40310, -686], $read($csv));
        $this->assertSame(['*6501, AUCHAN 1093M MARCOUSSIS FRA', 'MATTS COUVERTURE - 000071 / Payment on TID 80111029', 'MATTS COUVERTURE - 000071 / Fee'], array_column(app(MoneyImportService::class)->parse($csv), 'label'));
        // Avec de gros montants, dans tous les styles.
        $this->assertSame([-969, 123456, 250000], $read("Date;Libellé;Montant\n02/11/2026;CB A;-9.690\n03/11/2026;VIR B;1,234.560\n04/11/2026;VIR C;2500.000\n"));
        $this->assertSame([-969, 123456], $read("Date;Libellé;Montant\n02/11/2026;CB A;-9,690\n03/11/2026;VIR B;1 234,560\n"));
        $this->assertSame([-969, 40310], $read("Date;Libellé;Débit;Crédit\n02/11/2026;CB A;9.690;\n03/11/2026;VIR B;;403.100\n"));
        // De vrais milliers restent des milliers.
        $this->assertSame([-4520, 120000], $read("Date;Libellé;Montant\n02/11/2026;CB A;-45,20\n03/11/2026;VIR B;1.200\n"));
        $this->assertSame([-4500, 120000], $read("Date;Libellé;Montant\n02/11/2026;CB A;-45\n03/11/2026;VIR B;1.200\n"));
        $this->assertSame([-4520, 120000], $read("Date;Libellé;Montant\n02/11/2026;CB A;-45.20\n03/11/2026;VIR B;1,200\n"));
    }

    public function test_an_import_can_be_undone(): void
    {
        Carbon::setTestNow('2026-11-15 10:00');
        $this->signIn();
        $account = MoneyAccount::query()->where('scope', 'perso')->firstOrFail();
        $account->update(['opening_on' => '2026-10-01', 'opening_balance' => 50000]);
        $pdf = $this->pdf([['', 'Ancien solde au 30/09/2026', '', '1 000,00'], ['05/10', 'CB LIDL', '', '-50,00'], ['07/10', 'VIR MARTIN', '', '+700,00'], ['', 'Nouveau solde au 31/10/2026', '', '1 650,00']]);
        $import = function (string $name, string $content, array $more = []) use ($account) {
            $this->post(route('import.preview'), ['account_id' => $account->id, 'files' => [UploadedFile::fake()->createWithContent($name, $content)]])->assertRedirect(route('import.show'));
            $this->post(route('import.store'), ['import' => [1, 1]] + $more)->assertSessionHas('status');
        };
        $import('a.csv', "Date;Libellé;Montant\n02/10/2026;CB BRICO;-10,00\n");
        Carbon::setTestNow('2026-11-15 10:05');
        $import('b.pdf', $pdf, ['align' => '1']);
        $this->assertSame(3, MoneyTransaction::query()->where('source', 'import')->count());
        $this->assertNotSame(50000, $account->fresh()->opening_balance);

        $batches = $this->get(route('import.create'))->assertSee('Derniers imports')->assertSee('2 opérations')->viewData('batches');
        $this->assertSame([2, 1], $batches->map(fn ($b) => count($b['ids']))->all());
        $this->delete(route('import.undo'), ['import' => $batches[0]['id']])->assertSessionHas('status', 'Import annulé : 2 opérations retirées.');
        $this->assertSame(['CB BRICO'], MoneyTransaction::query()->where('source', 'import')->pluck('label')->all());
        $this->assertSame([50000, '2026-10-01'], [$account->fresh()->opening_balance, $account->fresh()->opening_on->toDateString()]);
        $this->delete(route('import.undo'), ['import' => $batches[0]['id']])->assertSessionHasErrors('undo');
        // Le même relevé peut être importé à nouveau.
        $import('b.pdf', $pdf);
        $this->assertSame(3, MoneyTransaction::query()->where('source', 'import')->count());
    }

    /** Relevés PDF, une mise en page par banque : [lignes de cellules]. */
    public function test_pdf_statements_of_each_bank(): void
    {
        Carbon::setTestNow('2026-11-15 10:00');
        $ops = [['05', 'CARTE X1234 CARREFOUR', -4520], ['07', 'VIR SEPA RECU CLIENT MARTIN', 120000], ['08', 'PRLV SEPA EDF', -8990], ['12', 'CB POINT P PARIS', -23415], ['20', 'VIR SEPA RECU DURAND', 45000]];
        $fr = fn (int $cents, string $dec = ',', string $sep = ' ') => number_format(abs($cents) / 100, 2, $dec, $sep);
        $columns = fn (string $day, string $label, int $cents, string $text) => $cents < 0 ? [$day, $label, $text, ''] : [$day, $label, '', $text];
        $layouts = [
            'symbole après le montant' => fn ($d, $l, $c) => $columns($d.'.10', $l, $c, $fr($c).' *'),
            'points de milliers' => fn ($d, $l, $c) => $columns($d.'/10/2026', $l, $c, $fr($c, ',', '.')),
            'espaces autour des virgules' => fn ($d, $l, $c) => $columns($d.' . 10', $l, $c, str_replace(',', ' , ', $fr($c))),
            'euro devant, point' => fn ($d, $l, $c) => $columns('Oct '.(int) $d.', 2026', $l, $c, '€'.$fr($c, '.', ',')),
            'date au milieu' => fn ($d, $l, $c) => [$l, $d.'.10.2026', '', ($c < 0 ? '-' : '+').$fr($c, ',', '.').'€'],
            'signe séparé, point' => fn ($d, $l, $c) => [$d.'/10', $l, '', ($c < 0 ? '- ' : '+ ').$fr($c, '.').' EUR'],
            'date ISO' => fn ($d, $l, $c) => ['2026-10-'.$d, $l, '', ($c < 0 ? '-' : '').$fr($c, '.')],
            'date avec une espace' => fn ($d, $l, $c) => $columns($d.' 10', $l, $c, $fr($c)),
        ];
        foreach ($layouts as $name => $layout) {
            $rows = array_map(fn ($op) => $layout(...$op), $ops);
            $read = app(MoneyImportService::class)->parse($this->pdf([['Date', 'Libellé', 'Débit', 'Crédit'], ...$rows]));
            $this->assertEqualsCanonicalizing(array_column($ops, 2), array_column($read, 'amount'), $name);
            $this->assertEqualsCanonicalizing(['2026-10-05', '2026-10-07', '2026-10-08', '2026-10-12', '2026-10-20'], array_column($read, 'date'), $name);
        }

        // La date une seule fois, au-dessus de ses opérations.
        $grouped = [];
        foreach ($ops as [$d, $l, $c]) {
            array_push($grouped, ['Lundi '.(int) $d.' octobre 2026', '', '', ''], [$l, '', '', ($c < 0 ? '-' : '+').$fr($c).' €']);
        }
        $this->assertEqualsCanonicalizing(array_column($ops, 2), array_column(app(MoneyImportService::class)->parse($this->pdf($grouped)), 'amount'));
    }

    /** Relevé en anglais dont chaque lettre est posée une à une sur la page (« 1,234.56 EUR »), avec ou sans les espaces. */
    public function test_english_statement_written_letter_by_letter(): void
    {
        Carbon::setTestNow('2026-11-15 10:00');
        $ops = [['05', 'Card payment CARREFOUR MARKET', -4520], ['07', 'Incoming transfer MARTIN', 120000], ['08', 'Direct debit EDF', -8990], ['20', 'Incoming transfer DURAND', 45000]];
        $money = fn (int $cents) => ($cents < 0 ? '-' : '').number_format(abs($cents) / 100, 2, '.', ',').' EUR';
        foreach (['d M Y', 'd/m/Y H:i', 'Y-m-d', 'M j, Y', 'j F Y'] as $format) {
            foreach ([true, false] as $spaces) {
                $balance = 181244;
                $rows = [
                    [[40, 'Example Payments Limited, company number 12345678, London, SE12QG']],
                    [[40, 'Opening balance:'], [200, $money($balance)]],
                    [[40, 'Closing balance:'], [200, $money($balance + array_sum(array_column($ops, 2)))]],
                    [[40, 'IBAN:'], [200, 'IE12 ABCD 9903 6510 1234 56']],
                    [[40, 'Date'], [150, 'Description'], [360, 'Amount'], [470, 'Balance']],
                ];
                foreach ($ops as [$day, $label, $cents]) {
                    $balance += $cents;
                    $rows[] = [[40, Carbon::parse('2026-10-'.$day.' 14:32')->format($format)], [150, $label], [360, $money($cents)], [470, $money($balance)]];
                }
                $service = app(MoneyImportService::class);
                $read = $service->parse($this->letters($rows, $spaces));
                $name = $format.($spaces ? '' : ' sans espaces');
                $this->assertSame(array_map(fn ($op) => ['2026-10-'.$op[0], $op[1], $op[2]], $ops), array_map(fn ($r) => [$r['date'], $r['label'], $r['amount']], $read), $name);
                $this->assertSame('ok', $service->pdfCheck['status'] ?? null, $name);
            }
        }
    }

    /** PDF minimal : une commande d'écriture par lettre, avec les largeurs de Helvetica. */
    private function letters(array $rows, bool $spaces): string
    {
        $width = fn (string $c) => (['i' => 222, 'j' => 222, 'l' => 222, ' ' => 278, 't' => 278, 'f' => 278, 'I' => 278, ',' => 278, '.' => 278, ':' => 278, '/' => 278, '-' => 333, 'r' => 333, 'c' => 500, 'k' => 500, 's' => 500, 'v' => 500, 'x' => 500, 'y' => 500, 'z' => 500, 'J' => 500, 'F' => 611, 'T' => 611, 'Z' => 611, 'L' => 556, 'm' => 833, 'M' => 833, 'w' => 722, 'O' => 778, 'Q' => 778, 'G' => 778][$c]
            ?? (preg_match('/[ABEKPSVXY]/', $c) ? 667 : (preg_match('/[CDHNRUW]/', $c) ? 722 : 556))) * 0.009;
        $stream = "BT\n/F1 9 Tf\n";
        foreach ($rows as $n => $cells) {
            foreach ($cells as [$x, $text]) {
                foreach (str_split($text) as $char) {
                    $stream .= $char === ' ' && ! $spaces ? '' : sprintf("1 0 0 1 %.3F %d Tm (%s) Tj\n", $x, 780 - 18 * $n, $char);
                    $x += $width($char);
                }
            }
        }
        $stream .= 'ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        $pdf = "%PDF-1.4\n";
        $offsets = '';
        foreach ($objects as $i => $object) {
            $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }

        return $pdf."xref\n0 6\n0000000000 65535 f \n".$offsets."trailer << /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF";
    }

    public function test_an_unread_csv_is_explained_without_its_data(): void
    {
        $this->signIn();
        $account = MoneyAccount::query()->firstOrFail();
        $this->post(route('import.preview'), ['account_id' => $account->id, 'files' => [UploadedFile::fake()->createWithContent('liste.csv', "Libellé;Montant;Client\nFromagerie;12,40;Josette\n")]])
            ->assertSessionHas('import_issue', 'columns')->assertSessionHasErrors('file');
        $report = (string) session('import_report');
        $this->assertStringContainsString('Séparateur : ;', $report);
        $this->assertStringContainsString('Libellé | Montant | aaaaaa', $report);
        foreach (['Fromagerie', 'Josette', '12,40'] as $private) {
            $this->assertStringNotContainsString($private, $report);
        }
        $this->get(route('import.create'))->assertSee('Détails techniques');
    }

    public function test_an_account_can_be_added_while_importing(): void
    {
        Carbon::setTestNow('2026-11-15 10:00');
        $this->signIn();
        $this->get(route('import.create'))->assertSee('Ajouter un compte');
        $this->get(route('accounts.index', ['ajouter' => 1, 'retour' => 'releve']))->assertOk()->assertSee('name="retour"', false)->assertSeeInOrder(['id="ajouter"', 'open', '<summary>'], false);
        $response = $this->post(route('accounts.store'), ['name' => 'Compte pro LCL', 'kind' => 'courant', 'scope' => 'pro', 'opening_balance' => '', 'opening_on' => '2026-11-15', 'retour' => 'releve']);
        $account = MoneyAccount::query()->where('name', 'Compte pro LCL')->sole();
        $response->assertRedirect(route('import.create', ['compte' => $account->id]));
        $this->get(route('import.create', ['compte' => $account->id]))->assertSeeInOrder(['<option value="'.$account->id.'"', 'selected', 'Compte pro LCL'], false);

        // Compte tout neuf, relevé d'octobre : son solde part de celui du relevé.
        $pdf = $this->pdf([['', 'Ancien solde au 30/09/2026', '', '1 000,00'], ['05/10', 'CB LIDL', '', '-50,00'], ['07/10', 'VIR MARTIN', '', '+700,00'], ['', 'Nouveau solde au 31/10/2026', '', '1 650,00']]);
        $this->post(route('import.preview'), ['account_id' => $account->id, 'files' => [UploadedFile::fake()->createWithContent('octobre.pdf', $pdf)]])->assertRedirect(route('import.show'));
        $this->get(route('import.show'))->assertSee('Caler le solde du compte');
        $this->post(route('import.store'), ['import' => [1, 1], 'align' => '1'])->assertSessionHas('status');
        $this->assertSame(['2026-11-01', 165000], [$account->fresh()->opening_on->toDateString(), $account->fresh()->balance()]);
    }

    /** @param list<list<string>> $rows */
    private function pdf(array $rows): string
    {
        $html = implode('', array_map(fn ($cells) => '<tr>'.implode('', array_map(fn ($cell, $i) => '<td style="width:'.[18, 46, 18, 18][$i].'%;text-align:'.($i > 1 ? 'right' : 'left').'">'.e($cell).'</td>', $cells, array_keys($cells))).'</tr>', $rows));
        $pdf = new Dompdf;
        $pdf->loadHtml('<meta charset="utf-8"><style>body{font-family:DejaVu Sans;font-size:10px}table{width:100%}</style><table>'.$html.'</table>');
        $pdf->render();

        return (string) $pdf->output();
    }

    private function signIn(): void
    {
        $this->app->instance(PushService::class, Mockery::spy(PushService::class));
        $this->actingAs(User::factory()->create());
        $this->post(route('setup.store'), ['code' => '482913', 'code_confirmation' => '482913', 'perso_balance' => '2 000'])->assertSessionHasNoErrors();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
