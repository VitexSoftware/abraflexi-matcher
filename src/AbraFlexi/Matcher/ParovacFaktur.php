<?php

declare(strict_types=1);

/**
 * This file is part of the  AbraFlexi Matcher package.
 *
 * (c) Vítězslav Dvořák <https://vitexsoftware.cz/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace AbraFlexi\Matcher;

use AbraFlexi\Banka;
use AbraFlexi\FakturaVydana;

/**
 * Invoice matching class.
 *
 * @copyright (c) 2018-2025, Vítězslav Dvořák
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
class ParovacFaktur extends \Ease\Sand
{
    /**
     * Restrict candidate invoices to types eligible for bank-payment settlement.
     */
    public const INVOICE_TYPE_FILTER = "((typDokl.typDoklK eq 'typDokladu.faktura') OR (typDokl.typDoklK eq 'typDokladu.zalohFaktura') OR (typDokl.typDoklK eq 'typDokladu.proforma'))";

    /**
     * account statements handler object.
     */
    public Banka $banker;

    /**
     * @var int Since when to start tracing documents?
     */
    public int $daysBack = 1;

    /**
     * @var array<string> Requied Config Keys
     */
    public array $cfgRequed = ['LABEL_OVERPAY', 'LABEL_INVOICE_MISSING', 'LABEL_UNIDENTIFIED'];

    /**
     * @var array<string, string>
     */
    public array $defaultHttpHeaders;

    /**
     * Invoice handler object.
     */
    private \AbraFlexi\FakturaPrijata|FakturaVydana $invoicer;

    /**
     * Configuration options.
     */
    private array $config = ['limit' => 0];
    private array $docTypes;

    /**
     * Bank account numbers found registered to more than one address, keyed by buc.
     *
     * @var array<string, array{companies: array<array{kod: string, nazev: string}>, documents: string[]}>
     */
    private array $duplicateBucs = [];

    /**
     * Invoice matcher.
     *
     * @param array $configuration
     */
    public function __construct($configuration = [])
    {
        $configuration['LABEL_OVERPAY'] = \Ease\Shared::cfg('MATCHER_LABEL_PREPLATEK', 'PREPLATEK');
        $configuration['LABEL_INVOICE_MISSING'] = \Ease\Shared::cfg('MATCHER_LABEL_CHYBIFAKTURA', 'CHYBIFAKTURA');
        $configuration['LABEL_UNIDENTIFIED'] = \Ease\Shared::cfg('MATCHER_LABEL_NEIDENTIFIKOVANO', 'NEIDENTIFIKOVANO');
        $this->config = array_merge($this->config, $configuration);

        foreach ($this->cfgRequed as $key) {
            if ((\array_key_exists($key, $this->config) === false) || empty($this->config[$key])) {
                throw new \Ease\Exception(sprintf(
                    _('Configuration key %s is not set'),
                    $key,
                ));
            }
        }

        $this->banker = new Banka(null, $this->config);
        $this->invoicer = new FakturaVydana(null, $this->config);
        $this->setObjectName();
    }

    /**
     * Start set date.
     */
    public function setStartDay(int $daysBack): self
    {
        if (null !== $daysBack) {
            $this->addStatusMessage('Start Date '.date(
                'Y-m-d',
                mktime(0, 0, 0, (int) date('m'), (int) date('d') - $daysBack, (int) date('Y')),
            ));
        }

        $this->daysBack = $daysBack;

        return $this;
    }

    /**
     * Prepare invoice helper.
     *
     * @return FakturaVydana
     */
    public function getInvoicer()
    {
        if (!\is_object($this->invoicer)) {
            $this->invoicer = new FakturaVydana(null, $this->config);
        }

        return $this->invoicer;
    }

    /**
     * Get unmatched payments within given days and direction.
     *
     * @param int    $daysBack  Maximum age of payment
     * @param string $direction Incoming or outcoming payents in|out
     *
     * @return array
     */
    public function getPaymentsToProcess(int $daysBack = 1, $direction = 'in')
    {
        $result = [];
        $this->banker->defaultUrlParams['order'] = 'datVyst@A';
        $this->banker->defaultUrlParams['limit'] = 0;
        $payments = $this->banker->getColumnsFromAbraFlexi(
            [
                'id',
                'kod',
                'varSym',
                'specSym',
                'sumCelkem',
                'buc',
                'iban',
                'bic',
                'banka',
                'smerKod',
                'mena',
                'datVyst',
                'typDokl',
            ],
            ["sparovano eq false AND typPohybuK eq '".(($direction === 'out') ? 'typPohybu.vydej' : 'typPohybu.prijem')."' AND storno eq false ".
                ($daysBack ? "AND datVyst gte '".(new \AbraFlexi\Date())->modify('-'.(string) $daysBack.' day')."' " : ''),
            ],
            'id',
        );

        if ($this->banker->lastResponseCode === 200) {
            if (empty($payments)) {
                $result = [];
            } else {
                $result = $payments;
            }
        }

        return $result;
    }

    /**
     * @param string $direction
     *
     * @return array
     */
    public function getPaymentsWithinPeriod(
        \DatePeriod $period,
        $direction = 'in',
    ) {
        $result = [];
        $this->banker->defaultUrlParams['order'] = 'datVyst@A';
        $conds['storno'] = false;
        $conds['sparovano'] = false;
        $conds['typPohybuK'] = ($direction === 'out') ? 'typPohybu.vydej' : 'typPohybu.prijem';
        $conds['datVyst'] = $period;
        $payments = $this->banker->getColumnsFromAbraFlexi([
            'id',
            'kod',
            'buc',
            'smerKod',
            'varSym',
            'specSym',
            'sumCelkem',
            'mena',
            'datVyst'], $conds, 'id');

        if ($this->banker->lastResponseCode === 200) {
            if (empty($payments)) {
                $result = [];
            } else {
                $result = $payments;
            }
        }

        return $result;
    }

    /**
     * Vrací neuhrazené faktury.
     *
     * @param array $cond Additional conditions
     *
     * @return array
     */
    public function getInvoicesToProcess(array $cond = [])
    {
        $this->getInvoicer();
        $this->invoicer->defaultUrlParams['includes'] = '/faktura-vydana/typDokl';

        return $this->searchInvoices(array_merge(["(stavUhrK is null OR stavUhrK eq 'stavUhr.castUhr') AND storno eq false"], $cond));
    }

    /**
     * Match Invoice with Payment.
     *
     * @param mixed            $invoiceData
     * @param \AbraFlexi\Banka $payment
     *
     * @return bool
     */
    public function issuedInvoiceMatchByBank($invoiceData, $payment)
    {
        $typDokl = $invoiceData['typDokl']->target;
        $docType = (string) $typDokl;
        $docTypeShowAs = $invoiceData['typDokl']->showAs;
        $invoiceData['typDokl'] = \AbraFlexi\Code::ensure($docType);
        $invoice = new FakturaVydana($invoiceData, $this->config);
        /*
         *    Standardní faktura (typDokladu.faktura)
         *    Dobropis/opravný daň. d. (typDokladu.dobropis)
         *    Zálohová faktura (typDokladu.zalohFaktura)
         *    Zálohový daňový doklad (typDokladu.zdd)
         *    Dodací list (typDokladu.dodList)
         *    Proforma (neúčetní) (typDokladu.proforma)
         *    Pohyb Kč / Zůstatek Kč (typBanUctu.kc)
         *    Pohyb měna / Zůstatek měna (typBanUctu.mena)
         */
        $matched = false;

        $overpay = \Ease\Shared::cfg('ABRAFLEXI_OVERPAY', '');

        switch ($docType) {
            case 'typDokladu.zalohFaktura':
            case 'typDokladu.faktura':
                $matched = $this->settleInvoice($invoice, $payment, $overpay);

                break;
            case 'typDokladu.proforma':
                $matched = $this->settleProforma($invoice, $payment, $overpay);

                break;
            case 'typDokladu.dobropis':
                $matched = $this->settleCreditNote($invoice, $payment);

                break;

            default:
                $this->addStatusMessage(
                    sprintf(
                        _('Unsupported document type: %s %s'),
                        $docTypeShowAs.' ('.$docType.'): '.$invoiceData['typDokl'],
                        $invoice->getApiURL(),
                    ),
                    'warning',
                );

                break;
        }

        // The advance is paid: the tax document it is deducted from follows
        if ($matched && $docType === AdvanceDeduction::ADVANCE_KIND) {
            $this->deductAdvance($invoice);
        }

        if (\strlen((string) $invoice->getDataValue('firma'))) {
            if (
                $matched && $this->savePayerAccount(
                    $invoice->getDataValue('firma'),
                    $payment,
                )
            ) {
                $this->addStatusMessage(sprintf(
                    _('new Bank account %s assigned to Address %s'),
                    $payment->getDataValue('buc').'/'.\AbraFlexi\Functions::uncode((string) $payment->getDataValue('smerKod')),
                    $invoice->getDataValue('firma')->showAs,
                ));
            }
        }

        if ($matched) {
            $paymentState = $this->banker->getColumnsFromAbraFlexi(['vazby,sparovano,jakUhrK'], ['id' => $payment, 'relations' => 'vazby']);
            $this->banker->takeData($paymentState[0]);
        }

        return $this->banker->getDataValue('sparovano');
    }

    /**
     * Matching outgoing invoices according to incoming payments in the bank.
     *
     * @return array{matched: string[], unmatched: string[]}
     */
    public function issuedInvoicesMatchingByBank(): array
    {
        $this->getInvoicer();
        $matched = [];
        $unmatched = [];
        $payments = $this->getPaymentsToProcess($this->daysBack, 'in');
        $this->addStatusMessage(sprintf(_('%d payments to process'), \count($payments)), 'info');

        foreach ($payments as $paymentData) {
            $this->banker->dataReset();
            $this->banker->setData($paymentData);
            $this->addStatusMessage(
                sprintf(
                    _('Checking Payment %s %s %s vs: %s from: %s %s'),
                    $paymentData['kod'],
                    $paymentData['sumCelkem'],
                    \AbraFlexi\Functions::uncode((string) $paymentData['mena']),
                    $paymentData['varSym'],
                    $paymentData['datVyst'],
                    $this->banker->getRecordCode(),
                ),
                'info',
            );
            $invoices = $this->findInvoices($paymentData);
            $foundMatch = false;

            if (\count($invoices) && \count(current($invoices))) {
                $prijatoCelkem = (float) $paymentData['sumCelkem'];
                $payment = new Banka($paymentData, $this->config);

                foreach ($invoices as $invoiceID => $invoiceData) {
                    if ($this->issuedInvoiceMatchByBank($invoiceData, $payment)) {
                        $matched[] = $invoiceData['kod'] ?? $invoiceID;
                        $foundMatch = true;

                        break;
                    }
                }
            }

            if (!$foundMatch) {
                if (isset($invoices) && \is_array($invoices) && \count($invoices)) {
                    foreach ($invoices as $invoiceID => $invoiceData) {
                        $unmatched[] = $invoiceData['kod'] ?? $invoiceID;
                    }
                } else {
                    $unmatched[] = $paymentData['kod'] ?? '';
                }
            }
        }

        // Advances that were paid some other way than by this run still get their tax document
        $this->deductPaidAdvances();

        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    /**
     * Matching issued invoices by variable symbol only.
     *
     * @return array{matched: string[], unmatched: string[], multiple: string[], overpaid: string[], underpaid: string[], duplicate_buc: array<string, array{companies: array<array{kod: string, nazev: string}>, documents: string[]}>}
     */
    public function issuedInvoicesMatchingByVarSym(): array
    {
        $this->getInvoicer();

        return $this->matchIssuedInvoicesBySingleField('varSym', function ($paymentData) {
            return $this->findInvoiceCandidatesByVarSym($paymentData);
        });
    }

    /**
     * Matching issued invoices by specific symbol only.
     *
     * @return array{matched: string[], unmatched: string[], multiple: string[], overpaid: string[], underpaid: string[], duplicate_buc: array<string, array{companies: array<array{kod: string, nazev: string}>, documents: string[]}>}
     */
    public function issuedInvoicesMatchingBySpecSym(): array
    {
        $this->getInvoicer();

        return $this->matchIssuedInvoicesBySingleField('specSym', function ($paymentData) {
            return $this->findInvoiceCandidatesBySpecSym($paymentData);
        });
    }

    /**
     * Matching issued invoices by bank account number only.
     *
     * @return array{matched: string[], unmatched: string[], multiple: string[], overpaid: string[], underpaid: string[], duplicate_buc: array<string, array{companies: array<array{kod: string, nazev: string}>, documents: string[]}>}
     */
    public function issuedInvoicesMatchingByAccountNo(): array
    {
        $this->getInvoicer();

        return $this->matchIssuedInvoicesBySingleField(
            'buc',
            function ($paymentData) {
                return $this->findInvoiceCandidatesByAccountNo($paymentData);
            },
            static function (array $paymentData) {
                // Domestic payments carry buc; foreign payments carry only an IBAN.
                return !empty($paymentData['buc']) || !empty($paymentData['iban']);
            },
        );
    }

    public function paymentToZDD($invoiceData): void
    {
        $return = $this->invoiceCopy($invoiceData, 'ZDD');
    }

    /**
     * Párování prichozich faktur podle odchozich plateb v bance.
     *
     * @return array{matched: string[], unmatched: string[]}
     */
    public function inInvoicesMatchingByBank(?\DatePeriod $range = null): array
    {
        $this->invoicer = new \AbraFlexi\FakturaPrijata(null, $this->config);
        $matched = [];
        $unmatched = [];

        foreach ($this->getPaymentsWithinPeriod($range, 'out') as $outPaymentId => $outPaymentData) {
            $this->banker->setData($outPaymentData, true);
            $this->banker->setMyKey($outPaymentId);
            $this->addStatusMessage(sprintf(
                'Processing Outgoing Payment %s %s %s vs: %s ss: %s %s',
                $outPaymentData['kod'],
                $outPaymentData['sumCelkem'],
                \AbraFlexi\Functions::uncode((string) $outPaymentData['mena']),
                $outPaymentData['varSym'],
                $outPaymentData['specSym'],
                $this->banker->getApiURL(),
            ), 'info');
            $inInvoicesToMatch = $this->findInvoices($outPaymentData);
            $foundMatch = false;

            switch (\count($inInvoicesToMatch)) {
                case 0:
                    $this->addStatusMessage(_('No incoming invoice found for outcoming payment'));

                    break;
                case 1:
                    $invoiceData = current($inInvoicesToMatch);
                    $invoiceID = key($inInvoicesToMatch);
                    $inInvoice = new FakturaVydana(
                        $invoiceData,
                        array_merge(
                            $this->config,
                            ['evidence' => 'faktura-prijata'],
                        ),
                    );

                    if ($this->settleInvoice($inInvoice, $this->banker)) {
                        $matched[] = $invoiceData['kod'] ?? $invoiceID;
                        $foundMatch = true;
                    }

                    break;

                default:
                    if (self::isSameCompany($inInvoicesToMatch)) {
                        foreach ($inInvoicesToMatch as $invoiceID => $invoiceData) {
                            $inInvoice = new FakturaVydana(
                                $invoiceData,
                                array_merge(
                                    $this->config,
                                    ['evidence' => 'faktura-prijata'],
                                ),
                            );

                            if ($this->settleInvoice($inInvoice, $this->banker)) {
                                $matched[] = $invoiceData['kod'] ?? $invoiceID;
                                $foundMatch = true;
                            }
                        }
                    } else {
                        $this->addStatusMessage(_('Match by bank here'));

                        foreach ($inInvoicesToMatch as $invoiceID => $invoiceData) {
                            $inInvoice = new FakturaVydana(
                                $invoiceData,
                                array_merge(
                                    $this->config,
                                    ['evidence' => 'faktura-prijata'],
                                ),
                            );

                            if ($this->settleInvoice($inInvoice, $this->banker)) {
                                $matched[] = $invoiceData['kod'] ?? $invoiceID;
                                $foundMatch = true;
                            }
                        }
                    }

                    break;
            }

            if (!$foundMatch) {
                if (isset($inInvoicesToMatch) && \is_array($inInvoicesToMatch) && \count($inInvoicesToMatch)) {
                    foreach ($inInvoicesToMatch as $invoiceID => $invoiceData) {
                        $unmatched[] = $invoiceData['kod'] ?? $invoiceID;
                    }
                } else {
                    $unmatched[] = $outPaymentData['kod'] ?? '';
                }
            }
        }

        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    /**
     * Obtain AbraFlexi company code for given bank account number.
     *
     * @param string $account
     * @param string $bankCode
     *
     * @return string Company Code
     */
    public function getCompanyForBUC($account, $bankCode = null)
    {
        $bucer = new \AbraFlexi\RW(null, ['evidence' => 'adresar-bankovni-ucet']);
        $companyRaw = $bucer->getColumnsFromAbraFlexi(
            ['firma'],
            empty($bankCode) ? ['buc' => $account] : ['buc' => $account, 'smerKod' => $bankCode],
        );

        return \array_key_exists(0, $companyRaw) ? $companyRaw[0]['firma'] : null;
    }

    /**
     * Check for common company.
     *
     * @param array $documents invoices or payments data
     *
     * @return bool All records have same company
     */
    public static function isSameCompany($documents)
    {
        return \count(\Ease\Functions::reindexArrayBy($documents, 'firma')) === 1;
    }

    /**
     * Check for common bank account.
     *
     * @param array $documents invoices or payments data
     *
     * @return bool All records have same bank account
     */
    public static function isSameAccount($documents)
    {
        return \count(\Ease\Functions::reindexArrayBy($documents, 'buc')) === 1;
    }

    /**
     * Párování faktur dle nezaplacenych faktur.
     */
    public function invoicesMatchingByInvoices(): void
    {
        foreach ($this->getInvoicesToProcess() as $invoiceData) {
            $payments = $this->findPayments($invoiceData);

            if (!empty($payments) && \count(current($payments))) {
                $typDokl = $invoiceData['typDokl'][0] ?? [];
                $docType = $typDokl['typDoklK'] ?? '';

                if (isset($typDokl['kod']) === false) {
                    $this->addStatusMessage(sprintf(_('Invoice %s has no document type'), $invoiceData['kod'] ?? $invoiceData['id']), 'warning');

                    continue;
                }

                $invoiceData['typDokl'] = \AbraFlexi\Code::ensure($typDokl['kod']);
                $invoice = new FakturaVydana($invoiceData, $this->config);
                $this->invoicer->setMyKey($invoiceData['id']);
                /*
                 *    Standardní faktura (typDokladu.faktura)
                 *    Dobropis/opravný daň. d. (typDokladu.dobropis)
                 *    Zálohová faktura (typDokladu.zalohFaktura)
                 *    Zálohový daňový doklad (typDokladu.zdd)
                 *    Dodací list (typDokladu.dodList)
                 *    Proforma (neúčetní) (typDokladu.proforma)
                 *    Pohyb Kč / Zůstatek Kč (typBanUctu.kc)
                 *    Pohyb měna / Zůstatek měna (typBanUctu.mena)
                 */

                foreach ($payments as $paymentData) {
                    $payment = new Banka($paymentData, $this->config);

                    switch ($docType) {
                        case 'typDokladu.zalohFaktura':
                        case 'typDokladu.faktura':
                            if ($this->settleInvoice($invoice, $payment) && $docType === AdvanceDeduction::ADVANCE_KIND) {
                                $this->deductAdvance($invoice);
                            }

                            break;
                        case 'typDokladu.proforma':
                            $this->settleProforma($invoice, $payment);

                            break;
                        case 'typDokladu.dobropis':
                            $this->settleCreditNote($invoice, $payment);

                            break;

                        default:
                            $this->addStatusMessage(
                                sprintf(
                                    _('Unsupported document type: %s %s'),
                                    ($typDokl['typDoklK']->showAs ?? '').' ('.$docType.'): '.$invoiceData['typDokl'],
                                    $invoice->getApiURL(),
                                ),
                                'warning',
                            );

                            break;
                    }
                }
            }
        }
    }

    /**
     * Provede "Zaplacení" vydaného dobropisu.
     *
     * @return int vysledek 0 = chyba, 1 = sparovano
     */
    public function settleCreditNote(FakturaVydana $invoice, Banka $payment)
    {
        $success = 0;
        $prijataCastka = (float) $payment->getDataValue('sumCelkem');

        if ($prijataCastka < $invoice->getDataValue('zbyvaUhradit')) { // Castecna uhrada
            $this->addStatusMessage(
                sprintf(
                    _('Partial payment - CREDIT NOTE: received: %s should be paid %s'),
                    $prijataCastka,
                    $invoice->getDataValue('zbyvaUhradit'),
                ),
                'warning',
            );
        }

        if ($prijataCastka > $invoice->getDataValue('zbyvaUhradit')) { // Castecna uhrada
            $this->addStatusMessage(
                sprintf(
                    _('Overpay - CREDIT NOTE: received: %s expected %s'),
                    $prijataCastka,
                    $invoice->getDataValue('zbyvaUhradit'),
                ),
                'warning',
            );
            $this->banker->dataReset();
            $this->banker->setDataValue('id', $payment->getMyKey());
            $this->banker->setDataValue('stitky', $this->config['LABEL_OVERPAY']);
            $this->banker->insertToAbraFlexi();
        }

        try {
            if ($invoice->sparujPlatbu($payment, 'castecnaUhrada')) { // Jak se ma AbraFlexi zachovat pri preplatku/nedoplatku
                $success = 1;
                $invoice->addStatusMessage(
                    sprintf(
                        _('Payment %s  %s was matched with credit note %s'),
                        (string) $payment,
                        $prijataCastka,
                        (string) $invoice,
                    ),
                    'success',
                );
                // PDF Danoveho dokladu priloz k nemu samemu
                // PDF Danoveho dokladu odesli mailem zakaznikovi y ABRAFLEXI( nasledne pouzit tabulku Mail/Gandalf)
            }
        } catch (\AbraFlexi\Exception $exc) {
            $success = 0;
        }

        return $success;
    }

    /**
     * Will make "payment" issued advance invoices.
     *
     * @return int vysledek 0 = chyba, 1 = sparovano, 2 sparovano a vytvorena faktura, -1 sparovnano ale chyba vytvoreni faktury
     */
    public function settleProforma(
        FakturaVydana $zaloha,
        Banka $payment,
    ) {
        $success = 0;
        $prijataCastka = (float) $payment->getDataValue('sumCelkem');
        $platba = new Banka(
            \AbraFlexi\Code::ensure($payment->getDataValue('kod')),
            $this->config,
        );

        try {
            if ($zaloha->sparujPlatbu($platba, 'castecnaUhrada')) {
                $success = 1;
                $zaloha->addStatusMessage(
                    sprintf(
                        _('Payment %s  %s %s was matched with advance %s'),
                        \AbraFlexi\Functions::uncode((string) $platba),
                        $prijataCastka,
                        \AbraFlexi\Functions::uncode((string) $payment->getDataValue('mena')),
                        (string) $zaloha,
                    ),
                    'success',
                );

                if ($zaloha->getDataValue('zbyvaUhradit') > $prijataCastka) { // Castecna Uhrada
                    //                //Castecna uhrada
                    //                //Vytvorit ZDD ve vysi payment
                    //                $zdd = new  FakturaVydana(['firma' => $zaloha->getDataValue('firma'),
                    //                    'zavTxt' => $zaloha->getDataValue('zavTxt').' DOPLNIT!!! ',
                    //                    'varSym' => $zaloha->getDataValue('varSym'),
                    //                    'popis' => 'Částečná úhrada '.$zaloha->getDataValue('kod')
                    //                ]);
                    //
                    //                $zdd->setDataValue('typDokl', 'code:ZDD');
                    // //                $zdd->setDataValue('zbyvaUhradit', 0); //Mozna nemusime resit -vymazat
                    // //                $zdd->setDataValue('sumCelkem', $prijataCastka);
                    //                $zdd->setDataValue('szbDphZakl',
                    //                    $zaloha->getDataValue('szbDphZakl'));
                    //                $zdd->setDataValue('bezPolozek', true);
                    // //                $zdd->setDataValue('stavUhrK', '');
                    //                $zdd->unsetDataValue('polozkyFaktury');
                    //
                    //                // ---------- Tady se resi sazby - nahrdit objektem pro praci s castkami --------------//
                    //                // DPH21
                    //                if ((float) $zaloha->getDataValue('sumCelkZakl')) {
                    //                    $sumZklZakl = $prijataCastka / ( 1 + (float) $zaloha->getDataValue('szbDphZakl')
                    //                        / 100 );
                    //
                    // //                    $zdd->setDataValue('sumZklZakl', round($sumZklZakl, 2));
                    // //                    $zdd->setDataValue('sumDphZakl',
                    // //                        round($prijataCastka - $sumZklZakl, 2));
                    //                    $zdd->setDataValue('sumCelkZakl', round($prijataCastka, 2));
                    //                    // DPH00
                    //                } else {
                    //                    if ((float) $zaloha->getDataValue('sumOsv')) {
                    // //                        $zdd->setDataValue('sumOsv', round($prijataCastka),
                    // //                            2);
                    //                    }
                    //                }
                    //                $result = $zdd->insertToAbraFlexi();
                    //
                    //                $zdd->loadFromAbraFlexi();
                    //                $zaloha->debug = true;
                    //                $zdd->debug    = true;
                    //
                    //
                    //                $targt      = $platba->apiURL.'/vytvor-zdd.json';
                    //                $zauctovani = '01-02';
                    //                $value      = $zaloha->getDataValue('kod').'^^^'.$zauctovani;
                    //                $sender     = new \AbraFlexi\RW();
                    //                $sender->setPostFields(['zalohaACleneni' => $value]);
                    //                $result     = $sender->performRequest($targt, 'POST', 'json');
                    //
                    //                $result = $zdd->odpocetZDD($zaloha,
                    //                    ['castkaMen' => $prijataCastka]);
                    //                if (isset($result['success']) && ($result['success'] == 'true')) {
                    //                    $success = 2;
                    //                    $zaloha->addStatusMessage(sprintf(_('Invoice #%s was matched with ZDD'),
                    //                            $kod), 'success');
                    //                } else {
                    //                    $success = -1;
                    //                    $zaloha->addStatusMessage(sprintf(_('Invoice #%s was not matched with ZDD'),
                    //                            $kod), 'error');
                    //                }
                    $zaloha->addStatusMessage(sprintf(_('Partial payment %s'), self::apiUrlToLink($zaloha->apiURL)), 'warning');
                    $zaloha->addStatusMessage(sprintf(_('Create ZDD: %s'), self::apiUrlToLink($platba->apiURL.'/vytvor-zdd')), 'debug');
                } else {
                    if ($prijataCastka > $zaloha->getDataValue('zbyvaUhradit')) { // Preplatek
                        $zaloha->addStatusMessage(sprintf(_('Overpay %s'), self::apiUrlToLink($platba->apiURL)), 'warning');
                    }

                    // Plna uhrada
                    // $toCopy['sumCelkem'] = $payment->getDataValue('sumCelkem');
                    // Dopsat pro vsechny mozne sazby dane - vytvorit objekt

                    $faktura2 = $this->invoiceCopy(
                        $zaloha,
                        [
                            'duzpUcto' => $platba->getDataValue('datVyst'),
                            'datVyst' => $platba->getDataValue('datVyst'),
                            'stavMailK' => 'stavMail.odeslat',
                        ],
                    );
                    $id = (int) $faktura2->getLastInsertedId();
                    $faktura2->loadFromAbraFlexi($id);
                    $kod = $faktura2->getDataValue('kod');
                    $faktura2->dataReset();
                    $faktura2->setDataValue('id', 'code:'.$kod);
                    $faktura2->setDataValue('typDokl', 'code:FAKTURA');
                    $result = $faktura2->odpocetZalohy($zaloha);

                    if ($result) {
                        $success = 2;
                        $zaloha->addStatusMessage(sprintf(_('The invoice %s has been matched'), $kod), 'success');
                    } else {
                        $success = -1;
                        $zaloha->addStatusMessage(sprintf(_('The invoice %s was not been matched'), $kod), 'error');
                    }
                }
            }
        } catch (\AbraFlexi\Exception $exc) {
            $this->addStatusMessage($exc->getMessage(), 'error');
            //            echo $exc->getTraceAsString();
        }

        return $success;
    }

    /**
     * Provede "Zaplacení" vydané faktury.
     *
     * @param FakturaVydana    $invoice Invoice to settle
     * @param \AbraFlexi\Banka $payment Payment to settle by
     * @param string           $overpay Code for type of overpayment
     *
     * @return int vysledek 0 = chyba, 1 = sparovano
     */
    public function settleInvoice($invoice, $payment, string $overpay = '')
    {
        $success = 0;
        $zbytek = 'ne';
        $prijataCastka = (float) $payment->getDataValue('sumCelkem');
        $zbyvaUhradit = $invoice->getDataValue('zbyvaUhradit');

        if ($prijataCastka < $zbyvaUhradit) { // Partial payment
            $this->addStatusMessage(
                sprintf(
                    _('Partial payment - INVOICE: recieved: %s %s has to be payed %s %s'),
                    $prijataCastka,
                    \AbraFlexi\Functions::uncode((string) $payment->getDataValue('mena')),
                    $zbyvaUhradit,
                    \AbraFlexi\Functions::uncode((string) $invoice->getDataValue('mena')),
                ),
                'warning',
            );
            $partialCredit = \Ease\Shared::cfg('ABRAFLEXI_PARTIAL_CREDIT', '');

            if (!empty($partialCredit)) {
                return $this->convertPartialPaymentToCredit($invoice, $payment, $partialCredit);
            }

            if (!\Ease\Shared::cfg('ABRAFLEXI_PARTIAL_MATCH', false)) {
                return 0; // Do not settle partial payment unless configured so
            }

            $zbytek = 'castecnaUhrada';
        }

        if ($prijataCastka > $zbyvaUhradit) { // Overpay
            $this->addStatusMessage(
                sprintf(
                    _('Overpay - INVOICE: recieved: %s %s excepted %s %s'),
                    $prijataCastka,
                    \AbraFlexi\Functions::uncode((string) $payment->getDataValue('mena')),
                    $zbyvaUhradit,
                    \AbraFlexi\Functions::uncode((string) $invoice->getDataValue('mena')),
                ),
                'event',
            );
            // $this->banker->insertToAbraFlexi(['id'=>$payment->getDataValue('id'), 'stitky'=>$this->config['LABEL_OVERPAY']]);
            $zbytek = 'ignorovat';

            if (empty($overpay)) {
                return 0; // Do not process overpay if configured so
            }
        }

        try {
            if ($invoice->sparujPlatbu($payment, $zbytek, $overpay)) { // Jak se ma AbraFlexi zachovat pri preplatku/nedoplatku
                $success = 1;
                $invoice->addStatusMessage(
                    sprintf(
                        _('Payment %s  %s %s was matched with invoice %s'),
                        \AbraFlexi\Functions::uncode((string) $payment->getRecordIdent()),
                        $prijataCastka,
                        \AbraFlexi\Functions::uncode((string) $payment->getDataValue('mena')),
                        \AbraFlexi\Functions::uncode((string) $invoice->getRecordIdent()),
                    ),
                    'success',
                );
            }
        } catch (\AbraFlexi\Exception $exc) {
            $this->banker->addStatusMessage($exc->getMessage(), 'error');
            $success = 0;
        }

        return $success;
    }

    /**
     * Is the deduction of paid advances switched on? (ABRAFLEXI_DEDUCT_ADVANCES, on by default)
     */
    public static function deductionEnabled(): bool
    {
        return filter_var(\Ease\Shared::cfg('ABRAFLEXI_DEDUCT_ADVANCES', 'true'), \FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Make the tax document of a paid advance invoice and deduct the advance from it.
     *
     * The result are two documents the customer holds: the advance, paid by the incoming payment, and the
     * tax document (an invoice) the paid advance is deducted from, so nothing is left to pay on it.
     * An advance that is not paid completely, is cancelled or was deducted already is left alone.
     *
     * @param FakturaVydana $advance the advance invoice (only its id is needed)
     *
     * @return null|FakturaVydana the tax document, null when nothing was made
     */
    public function deductAdvance(FakturaVydana $advance): ?FakturaVydana
    {
        if (!self::deductionEnabled()) {
            return null;
        }

        $id = (int) $advance->getRecordID();

        if ($id < 1) {
            return null;
        }

        $invoicer = new FakturaVydana(null, $this->config);
        $known = $invoicer->getColumnsInfo();
        $columns = array_values(array_filter(
            array_merge(['id', 'kod', 'sumCelkem', 'zbyvaUhradit', 'stavUhrK', 'storno'], AdvanceDeduction::HEADER_COLUMNS),
            static fn (string $column): bool => \array_key_exists($column, $known),
        ));
        $rows = $invoicer->getColumnsFromAbraFlexi($columns, ['id' => $id]);
        $head = \is_array($rows) && $invoicer->lastResponseCode === 200 ? (array) ($rows[0] ?? []) : [];
        $code = \AbraFlexi\Functions::uncode((string) ($head['kod'] ?? $id));

        if ($head === []) {
            return null;
        }

        if (filter_var($head['storno'] ?? false, \FILTER_VALIDATE_BOOLEAN) || abs((float) ($head['zbyvaUhradit'] ?? 1)) > 0.004) {
            $this->addStatusMessage(sprintf(_('Advance %s is not paid completely: no tax document is made'), $code), 'debug');

            return null;
        }

        $linkRows = $invoicer->getColumnsFromAbraFlexi(['id'], ['id' => $id, 'relations' => 'vazby']);

        // Fail closed: when the links cannot be read for sure, whether the advance was deducted is not known,
        // and a second tax document would be a duplicate financial document
        if ($invoicer->lastResponseCode !== 200 || !\is_array($linkRows) || !isset($linkRows[0]) || !\array_key_exists('vazby', $linkRows[0])) {
            $this->addStatusMessage(sprintf(_('Links of advance %s cannot be read: no tax document is made'), $code), 'warning');

            return null;
        }

        $links = \is_array($linkRows[0]['vazby']) ? $linkRows[0]['vazby'] : [];

        if (AdvanceDeduction::isDeducted($links)) {
            $this->addStatusMessage(sprintf(_('Advance %s was deducted already'), $code), 'debug');

            return null;
        }

        $items = $this->getAdvanceItems($id);

        if ($items === []) {
            $this->addStatusMessage(sprintf(_('Advance %s has no items: no tax document is made'), $code), 'warning');

            return null;
        }

        $taxDocument = new FakturaVydana(
            AdvanceDeduction::taxDocument($head, (string) \Ease\Shared::cfg('ABRAFLEXI_TAXDOC_DOCTYPE', AdvanceDeduction::DEFAULT_TAX_DOCUMENT_TYPE), date('Y-m-d'), $items),
            $this->config,
        );
        $taxDocument->setDataValue('odpocty-zaloh', AdvanceDeduction::deduction($code, (float) $head['sumCelkem']));
        $taxDocument->insertToAbraFlexi();

        if ($taxDocument->lastResponseCode !== 201) {
            $this->addStatusMessage(sprintf(_('Tax document of advance %s was not made'), $code), 'error');

            return null;
        }

        // The answer of AbraFlexi carries the id only: read the document to learn its code
        $created = new FakturaVydana((int) $taxDocument->getLastInsertedId(), $this->config);

        $this->addStatusMessage(sprintf(
            _('Tax document %s was made and advance %s deducted from it'),
            \AbraFlexi\Functions::uncode((string) $created->getRecordCode()),
            $code,
        ), 'success');

        return $created;
    }

    /**
     * Tax documents of the advances that are paid and were not deducted yet.
     *
     * Advances are paid also by hand and by AbraFlexi's own matching, not only by this program.
     *
     * @return array<int, string> codes of the tax documents made
     */
    public function deductPaidAdvances(): array
    {
        if (!self::deductionEnabled()) {
            return [];
        }

        $done = [];
        $rows = $this->getInvoicer()->getColumnsFromAbraFlexi(['id', 'kod'], [
            "typDokl.typDoklK eq '".AdvanceDeduction::ADVANCE_KIND."' AND stavUhrK eq 'stavUhr.uhrazeno' AND storno eq false AND datVyst >= '".$this->getStartingDay()->format('Y-m-d')."'",
            'limit' => 0,
        ]);

        foreach (\is_array($rows) ? $rows : [] as $row) {
            $taxDocument = $this->deductAdvance(new FakturaVydana((int) $row['id'], $this->config));

            if ($taxDocument !== null) {
                $done[] = \AbraFlexi\Functions::uncode((string) $taxDocument->getRecordCode());
            }
        }

        return $done;
    }

    /**
     * Items of an advance as rows of the columns the tax document takes over.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getAdvanceItems(int $advanceId): array
    {
        // the connection of this run (server, company, login), not the defaults of the process
        $items = new \AbraFlexi\RO(null, array_merge($this->config, ['evidence' => 'faktura-vydana-polozka']));
        $known = $items->getColumnsInfo();
        $columns = array_values(array_filter(
            AdvanceDeduction::ITEM_COLUMNS,
            static fn (string $column): bool => \array_key_exists($column, $known),
        ));
        $rows = $items->getColumnsFromAbraFlexi($columns, ['doklFak' => $advanceId, 'limit' => 0]);

        if ($items->lastResponseCode !== 200 || !\is_array($rows)) {
            return [];
        }

        // only what belongs to this advance: a tax document must never take over items of another document
        return array_values(array_filter($rows, static function ($row) use ($advanceId): bool {
            return \is_array($row) && (!\array_key_exists('doklFak', $row) || (int) \AbraFlexi\Functions::uncode((string) $row['doklFak']) === $advanceId);
        }));
    }

    /**
     * Provizorní zkopírování faktury.
     *
     * @see https://www.flexibee.eu/podpora/Tickets/Ticket/View/28848 Chyba při Provádění akcí přes REST API JSON
     *
     * @param array<string, string> $extraValues Extra hodnoty pro kopii faktury
     */
    public function invoiceCopy(FakturaVydana $invoice, array $extraValues = []): FakturaVydana
    {
        if (isset($extraValues['datVyst'])) {
            $today = $extraValues['datVyst'];
        } else {
            $today = date('Y-m-d');
        }

        $copyer = new \AbraFlexi\Bricks\Convertor(
            $invoice,
            new FakturaVydana(array_merge(
                ['typDokl' => 'code:FAKTURA',
                    'duzpPuv' => $today,
                    'duzpUcto' => $today,
                    'datUcto' => $today,
                    'stavMailK' => 'stavMail.neodesilat',
                ],
                $extraValues,
            )),
        );

        $invoice2 = $copyer->conversion();
        // //        $invoice2->debug = true;

        if (!\array_key_exists('datSplat', $extraValues)) {
            $invoice2->unsetDataValue('datSplat');
        }

        if ($invoice2->getDataValue('stavUhrK') !== 'stavUhr.uhrazenoRucne') {
            $invoice2->unsetDataValue('stavUhrK');
        }

        $polozky = $invoice2->getDataValue('polozkyDokladu');
        $invoice2->unsetDataValue('polozkyDokladu');

        if (\is_array($polozky) && \count($polozky)) {
            foreach ($polozky as $pid => $polozka) {
                unset($polozka['id'], $polozka['datUcto'], $polozka['doklFak'], $polozka['ucetni']);

                if (\array_key_exists('stitky', $polozka)) {
                    $labelsFiltered = [];
                    $labels = \is_array($polozka['stitky']) ? $polozka['stitky'] : \AbraFlexi\Stitek::listToArray($polozka['stitky']);

                    foreach ($labels as $label) {
                        if (!preg_match('/^API/', $label)) {
                            $labelsFiltered[] = $label;
                        }
                    }

                    if (\count($labelsFiltered)) {
                        $polozka['stitky'] = $labelsFiltered;
                    } else {
                        unset($polozka['stitky']);
                    }
                }

                $invoice2->addArrayToBranch($polozka);
            }
        }

        if ($invoice2->sync()) {
            $invoice->addStatusMessage(sprintf(
                _('Invoice %s %s was created from %s %s'),
                \AbraFlexi\Functions::uncode((string) $invoice2->getRecordCode()),
                $invoice2->getApiURL(),
                \AbraFlexi\Functions::uncode((string) $invoice->getRecordCode()),
                $invoice->getApiURL(),
            ), 'success');
        }

        return $invoice2;
    }

    /**
     * @param FakturaVydana $invoice ZDD
     * @param Banka         $payment Income
     */
    public function hotfixDeductionOfAdvances(FakturaVydana $invoice, Banka $payment): void
    {
        $this->vytvorVazbuZDD($payment->getData(), $invoice->getRecordID());
    }

    /**
     * Filter duplicate invoices.
     *
     * @param array $vInvoices new invoices
     * @param array $invoices  current invoices
     */
    public static function unifyInvoices(array $vInvoices, &$invoices): void
    {
        if (\count($vInvoices)) {
            foreach ($vInvoices as $invoiceID => $invoice) {
                if (!\array_key_exists($invoiceID, $invoices)) {
                    $invoices[$invoiceID] = $invoice;
                }
            }
        }
    }

    /**
     * Najde vydané faktury.
     *
     * @param array $paymentData
     *
     * @return array
     */
    public function findInvoices($paymentData)
    {
        $invoices = [];
        $vInvoices = [];
        $sInvoices = [];
        $uInvoices = [];
        $bInvoices = [];
        $invoicesForBuc = [];

        $typDokl = self::INVOICE_TYPE_FILTER;

        if (!empty($paymentData['varSym'])) {
            $vInvoices = $this->findInvoice(['varSym' => (int) $paymentData['varSym'], $typDokl]);
        }

        if (empty($vInvoices)) {
            if (!empty($paymentData['specSym'])) {
                // Faktury vydane "firma":"code:02100",
                // Adresar: ext:lms.cstmr:2365
                $uInvoices = $this->findInvoice(['firma' => sprintf('code:%05s', $paymentData['specSym']), $typDokl]);
            }

            if (!empty($paymentData['specSym'])) {
                $sInvoices = $this->findInvoice(['specSym' => $paymentData['specSym'], $typDokl]);
            }

            if ($paymentData['buc']) {
                $bInvoices = self::filterByMatchingBankCode(
                    $this->findInvoice(['buc' => $paymentData['buc']]),
                    $paymentData['smerKod'] ?? null,
                );
                $addressForBuc = $this->bucToAddress($paymentData['buc'], $paymentData);

                if (\strlen((string) $addressForBuc)) {
                    $invoicesForBuc = $this->findInvoice(['firma' => $addressForBuc, $typDokl]);
                }
            }
        }

        self::unifyInvoices($vInvoices, $invoices);
        self::unifyInvoices($uInvoices, $invoices);
        self::unifyInvoices($sInvoices, $invoices);
        self::unifyInvoices($bInvoices, $invoices);
        self::unifyInvoices($invoicesForBuc, $invoices);

        return self::reorderInvoicesByAge($invoices);
    }

    /**
     * Reorder invoices by Age.
     *
     * @return array Older First sorted invoices
     */
    public static function reorderInvoicesByAge(array $invoices)
    {
        $invoicesByAge = [];
        $invoicesByAgeRaw = [];

        foreach ($invoices as $invoiceData) {
            $invoicesByAgeRaw[$invoiceData['datVyst']->getTimestamp()] = $invoiceData;
        }

        ksort($invoicesByAgeRaw);

        foreach ($invoicesByAgeRaw as $invoiceData) {
            $invoicesByAge[$invoiceData['kod']] = $invoiceData;
        }

        return $invoicesByAge;
    }

    /**
     * Search for incomming payments.
     *
     * @param array $invoiceData
     *
     * @return array
     */
    public function findPayments($invoiceData)
    {
        $pays = [];
        $sPays = [];
        $bPays = [];

        if (\array_key_exists('varSym', $invoiceData) && !empty($invoiceData['varSym'])) {
            $sPays = $this->findPayment(['varSym' => $invoiceData['varSym']]);

            if (\is_array($sPays)) {
                $pays = $sPays;
            }
        }

        if (\array_key_exists('specSym', $invoiceData) && !empty($invoiceData['specSym'])) {
            $sPays = $this->findPayment(['specSym' => $invoiceData['specSym']]);

            if (\is_array($bPays)) {
                $pays = $bPays;
            }
        }

        if (\array_key_exists('buc', $invoiceData) && !empty($invoiceData['buc'])) {
            $bPays = $this->findPayment(['buc' => $invoiceData['buc']]);

            if ($bPays) {
                foreach ($bPays as $payID => $payment) {
                    if (!\array_key_exists($payID, $pays)) {
                        $pays[$payID] = $payment;
                    }
                }
            }
        }

        return $pays;
    }

    /**
     * Returns invoices corresponding to the specified parameters.
     *
     * @param array $what
     *
     * @return array
     */
    public function findInvoice($what)
    {
        return $this->searchInvoices(['('.\AbraFlexi\Functions::flexiUrl($what, 'AND').") AND (stavUhrK is null OR stavUhrK eq 'stavUhr.castUhr') AND storno eq false"]);
    }

    /**
     * Vrací neuhrazene faktury odpovídající zadaným parametrům.
     *
     * @param array $what
     *
     * @return array
     */
    public function searchInvoices($what)
    {
        $result = null;
        $this->getInvoicer()->defaultUrlParams['order'] = 'datVyst@A';
        $this->getInvoicer()->defaultUrlParams['limit'] = 0;
        $this->invoicer->defaultUrlParams['includes'] = '/faktura-vydana/typDokl';
        $invoices = $this->invoicer->getColumnsFromAbraFlexi([
            'id',
            'kod',
            'stavUhrK',
            'zbyvaUhradit',
            'firma',
            'buc',
            'iban',
            'smerKod',
            'mena',
            'varSym',
            'specSym',
            'typDokl(typDoklK,kod)',
            'sumCelkem',
            'duzpPuv',
            'stitky',
            'typDokl',
            'datVyst',
        ], $what, 'id');

        if ($this->invoicer->lastResponseCode === 200) {
            $result = $invoices;
        }

        unset($this->invoicer->defaultUrlParams['includes']);

        return $result;
    }

    /**
     * Vrací nesparovane platby odpovídající zadaným parametrům.
     *
     * @return array
     */
    public function findPayment(array $what, string $mode = 'and')
    {
        $result = null;
        $this->banker->defaultUrlParams['order'] = 'datVyst@A';
        $this->banker->defaultUrlParams['limit'] = '0';
        $payments = $this->banker->getColumnsFromAbraFlexi(
            [
                'kod',
                'varSym',
                'specSym',
                'buc',
                'sumCelkem',
                'mena',
                'stitky',
                'datVyst'],
            ['('.\AbraFlexi\Functions::flexiUrl($what, $mode).") AND sparovano eq 'false'"],
            'kod',
        );

        if ($this->banker->lastResponseCode === 200) {
            $result = $payments;
        }

        return $result;
    }

    /**
     * Najde nejlepší platbu pro danou fakturu.
     *
     * @param array         $payments pole příchozích plateb
     * @param FakturaVydana $invoice  faktura ke spárování
     *
     * @return ?\AbraFlexi\Banka Bankovní pohyb
     */
    public function findBestPayment($payments, $invoice)
    {
        $value = $invoice->getDataValue('sumCelkem');

        foreach ($payments as $paymentID => $payment) {
            if ($payment['sumCelkem'] === $value) {
                return new Banka(
                    \AbraFlexi\Code::ensure($payments[$paymentID]['kod']),
                    $this->config,
                );
            }
        }

        $symbol = $invoice->getDataValue('specSym');
        $this->addStatusMessage(sprintf(
            _('Payment for invoice %s was not found'),
            self::apiUrlToLink($invoice->apiURL),
        ), 'warning');

        return null;
    }

    /**
     * Change url to html link.
     *
     * @param string $apiURL
     *
     * @return string
     */
    public static function apiUrlToLink($apiURL)
    {
        return str_replace(
            '.json?limit=0',
            '',
            preg_replace(
                "#(^|[\n ])([\\w]+?://[\\w\\#$%&~/.\\-;:=,?@\\[\\]+]*)#is",
                '\\1<a href="\\2" target="_blank" rel="nofollow">\\2</a>',
                $apiURL,
            ),
        );
    }

    /**
     * Return Document original type.
     *
     * @param string $typDokl
     *
     * @return string typDokladu.faktura|typDokladu.dobropis|
     *                typDokladu.zalohFaktura|typDokladu.zdd|
     *                typDokladu.dodList|typDokladu.proforma|
     *                typBanUctu.kc|typBanUctu.mena
     */
    public function getOriginDocumentType($typDokl)
    {
        if (empty($this->docTypes)) {
            $this->docTypes = $this->getDocumentTypes();
        }

        $documentType = \AbraFlexi\Functions::uncode((string) $typDokl);

        return \array_key_exists($documentType, $this->docTypes) ? $this->docTypes[$documentType] : 'typDokladu.neznamy';
    }

    /**
     * Assign Bank Account to Address.
     *
     * @param \AbraFlexi\Adresar|string $payer   Object or code: identier
     * @param \AbraFlexi\Banka          $payment Payment object
     *
     * @return bool account was assigned to Address
     */
    public function savePayerAccount($payer, $payment)
    {
        $result = null;

        if (empty($payer)) {
            return $result;
        }

        $buc = $payment->getDataValue('buc');

        if (!empty($buc)) {
            // Domestic payment: identified by account number + bank code.
            if (self::isKnownBankAccountForAddress($payer, $buc, $payment->getDataValue('smerKod'))) {
                $result = $this->assignBankAccountToAddress($payer, $payment);
            }

            return $result;
        }

        $iban = self::normalizeIban($payment->getDataValue('iban'));

        // Foreign payment: no buc/smerKod, identified by IBAN instead.
        if (!empty($iban) && self::isKnownIbanForAddress($payer, $iban)) {
            $result = $this->assignBankAccountToAddress($payer, $payment);
        }

        return $result;
    }

    /**
     * Account number alone is not unique across banks - different banks can
     * issue the same account number - so an account is only considered
     * "known" for the address when both buc and smerKod match an existing
     * record (or, if the address' record has no smerKod on file, when buc
     * alone matches, to stay compatible with older/incomplete records).
     *
     * @param \AbraFlexi\Adresar $address
     * @param string             $buc
     * @param null|string        $smerKod
     *
     * @return bool
     */
    public static function isKnownBankAccountForAddress($address, $buc, $smerKod = null)
    {
        $bucer = new \AbraFlexi\RW(null, ['evidence' => 'adresar-bankovni-ucet']);
        $accountsRaw = $bucer->getColumnsFromAbraFlexi(
            ['buc', 'smerKod'],
            ['firma' => $address],
        );

        foreach ($accountsRaw as $account) {
            if ((string) ($account['buc'] ?? '') !== (string) $buc) {
                continue;
            }

            $knownSmerKod = (string) ($account['smerKod'] ?? '');

            if ($knownSmerKod === '' || $knownSmerKod === (string) $smerKod) {
                return false;
            }
        }

        return true;
    }

    /**
     * Foreign payments carry no account number/bank code - only an IBAN,
     * which already fully identifies the bank and account on its own.
     *
     * @param \AbraFlexi\Adresar $address
     * @param string             $iban
     *
     * @return bool
     */
    public static function isKnownIbanForAddress($address, $iban)
    {
        $bucer = new \AbraFlexi\RW(null, ['evidence' => 'adresar-bankovni-ucet']);
        $accountsRaw = $bucer->getColumnsFromAbraFlexi(
            ['iban'],
            ['firma' => $address],
        );

        $iban = self::normalizeIban($iban);

        foreach ($accountsRaw as $account) {
            if (self::normalizeIban($account['iban'] ?? '') === $iban) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve which address a bank account number belongs to. The account
     * number alone is not unique across banks - different banks can issue
     * the same account number - so whenever the bank code (smerKod) is
     * known on both sides, records for a different bank are discarded to
     * avoid conflating accounts that merely share a number. Address records
     * with no smerKod on file are kept (buc alone is all that was ever
     * recorded for them), to stay compatible with older/incomplete data.
     *
     * @param string $buc
     * @param array  $paymentData Payment row being processed when this lookup was
     *                            triggered; its smerKod narrows the match to the
     *                            correct bank, and it's used to identify the
     *                            document in the log/report when the buc (+bank)
     *                            turns out ambiguous
     *
     * @return string Address code
     */
    public function bucToAddress($buc, array $paymentData = [])
    {
        $bucer = new \AbraFlexi\RW(null, ['evidence' => 'adresar-bankovni-ucet']);
        $accountsRaw = self::filterByMatchingBankCode(
            $bucer->getColumnsFromAbraFlexi(['firma', 'smerKod'], ['buc' => $buc]),
            $paymentData['smerKod'] ?? null,
        );

        if (\count($accountsRaw) > 1) {
            $document = $paymentData['kod'] ?? $paymentData['id'] ?? '';
            $this->addStatusMessage(
                $buc.' is assigned to multiple companies'.($document !== '' ? ' (processing document '.$document.')' : ''),
                'event',
            );
            $this->recordDuplicateBuc((string) $buc, $accountsRaw, (string) $document);
            $accountsRaw = [];
        }

        return empty($accountsRaw) ? '' : reset($accountsRaw)['firma'];
    }

    /**
     * Resolve which address an IBAN belongs to. Used for foreign payments,
     * which carry no account number/bank code - the IBAN already fully
     * identifies the bank and account on its own, so no extra bank-code
     * filtering is needed here (unlike bucToAddress()).
     *
     * @param string $iban
     * @param array  $paymentData Payment row being processed when this lookup was
     *                            triggered, used only to identify the document in
     *                            the log/report when the IBAN turns out ambiguous
     *
     * @return string Address code
     */
    public function ibanToAddress($iban, array $paymentData = [])
    {
        $iban = self::normalizeIban($iban);
        $bucer = new \AbraFlexi\RW(null, ['evidence' => 'adresar-bankovni-ucet']);
        $accountsRaw = $bucer->getColumnsFromAbraFlexi(
            ['firma'],
            ['iban' => $iban],
        );

        if (\count($accountsRaw) > 1) {
            $document = $paymentData['kod'] ?? $paymentData['id'] ?? '';
            $this->addStatusMessage(
                $iban.' is assigned to multiple companies'.($document !== '' ? ' (processing document '.$document.')' : ''),
                'event',
            );
            $this->recordDuplicateBuc((string) $iban, $accountsRaw, (string) $document);
            $accountsRaw = [];
        }

        return empty($accountsRaw) ? '' : reset($accountsRaw)['firma'];
    }

    /**
     * Bank account numbers found registered to more than one address during
     * the current matching run.
     *
     * @return array<string, array{companies: array<array{kod: string, nazev: string}>, documents: string[]}>
     */
    public function getDuplicateBucs(): array
    {
        return $this->duplicateBucs;
    }

    /**
     * Assign Bank Account to Address.
     *
     * @param \AbraFlexi\Adresar|string $address Object or code: identier
     * @param \AbraFlexi\Banka          $payment
     *
     * @return bool added ?
     */
    public static function assignBankAccountToAddress($address, $payment)
    {
        $bucer = new \AbraFlexi\RW(null, ['evidence' => 'adresar-bankovni-ucet']);

        try {
            $bucer->insertToAbraFlexi(['firma' => $address, 'buc' => $payment->getDataValue('buc'),
                'smerKod' => (string) ($payment->getDataValue('smerKod') ?? ''), 'iban' => self::normalizeIban($payment->getDataValue('iban')),
                'bic' => $payment->getDataValue('bic'), 'poznam' => _('Added by script')]);
        } catch (\AbraFlexi\Exception $exc) {
            $payment->addStatusMessage(sprintf(
                _('Failed to save payer bank account %s for address %s: %s'),
                $payment->getDataValue('buc'),
                (string) $address,
                $exc->getMessage(),
            ), 'warning');

            return false;
        }

        return $bucer->lastResponseCode === 201;
    }

    /**
     * @param array $paymentData
     * @param int   $invoiceId
     */
    public function vytvorVazbuZDD($paymentData, $invoiceId): void
    {
        $modul = 'banka'; // pokladna

        $this->banker->setData($paymentData);
        $this->banker->ignore404(true);

        if ($this->banker->lastResponseCode === 200) {
            $headersBackup = $this->defaultHttpHeaders;
            $bankID = $this->banker->getDataValue('id');
            $this->defaultHttpHeaders['Accept'] = 'text/html';
            $this->banker->setPostFields(http_build_query(['modul' => $modul, 'submit' => 'OK']));
            $this->banker->performRequest(
                $invoiceId.'/vytvor-vazbu-zdd/'.$bankID,
                'GET',
                'json',
            );
            $responseArr = explode("\n", $this->banker->lastCurlResponse);
            $result = true;
            $message = '';

            foreach ($responseArr as $lineNo => $responseLine) {
                if (strstr($responseLine, '<ul class = "abraflexi-errors">')) {
                    $message = trim($responseArr[$lineNo + 1]);
                    $result = false;
                }

                if (strstr($responseLine, '<div class = "alert alert-success">')) {
                    $message = strip_tags(html_entity_decode(trim($responseArr[$lineNo + 1])));
                    $result = true;
                }
            }

            if ($result === true) {
                $this->addStatusMessage(empty($message) ? $this->getDataValue('kod').'/vytvor-vazbu-zdd/'.$bankID : $message, 'success');
            } else {
                $this->addStatusMessage($this->getDataValue('kod').'/vytvor-vazbu-zdd/'.$bankID, 'warning');
            }

            $this->defaultHttpHeaders = $headersBackup;
        }
    }

    /**
     * Reindex array of Invoice Data by datVyst or another column with date.
     *
     * @param array $invoices
     * @param mixed $sortBy
     *
     * @return array
     */
    public static function reindexInvoicesByDate($invoices, $sortBy = 'datVyst')
    {
        return \Ease\Functions::reindexArrayBy($invoices, $sortBy);
    }

    /**
     * Document types of Invoices.
     *
     * @return array
     */
    public function getDocumentTypes()
    {
        return $this->invoicer->getColumnsFromAbraFlexi(['kod'], ['evidence' => 'typ-faktury-vydane'], 'kod');
    }

    /**
     * Match invoices for given payment.
     *
     * @param \AbraFlexi\Banka $payment
     *
     * @return int
     */
    public function matchingByBank($payment = null)
    {
        $success = 0;
        $varSym = $this->banker->getDataValue('varSym');

        if ($varSym) {
            $invoices = $this->findInvoices(['varSym' => $varSym]);

            foreach ($invoices as $invoice) {
                $success += $this->settleInvoice(new FakturaVydana($invoice), $payment ?: $this->banker);
            }
        }

        return $success;
    }

    public function getStartingDay(): \DateTime
    {
        return (new \DateTime())->modify(sprintf('%+d day', -$this->daysBack));
    }

    public static function hasOverpay(\AbraFlexi\Adresar $company, string $overpaymentType): bool
    {
        $liability = new \AbraFlexi\Zavazek();

        $overpayments = $liability->getColumnsFromAbraFlexi('id', ['typDokl' => \AbraFlexi\Code::ensure($overpaymentType), 'firma' => $company]);

        return empty($overpayments) === false;
    }

    public function useOverpayments(string $overpaymentType): void
    {
        $liability = new \AbraFlexi\Zavazek();

        $overpaymenters = $liability->getColumnsFromAbraFlexi('id', ['typDokl' => \AbraFlexi\Code::ensure($overpaymentType)], 'firma');

        $invoices = $this->getInvoicesToProcess(['firma' => $overpaymenters]);

        foreach ($invoices as $invoiceData) {
            $faktura = new FakturaVydana($invoiceData, $this->config);
            $faktura->performAction('uhrad-preplatky');

            if ($faktura->lastResponseCode === 201) {
                $this->addStatusMessage(sprintf(_('Invoice %s: attempted payment of overpayments'), $invoiceData['kod'] ?? $invoiceData['id']), 'debug');
            }
        }
    }

    /**
     * @return array<\AbraFlexi\Adresar>
     */
    public static function getOverpayers(string $overpaymentType): array
    {
        $liability = new \AbraFlexi\Zavazek();
        $overpayers = [];

        foreach ($liability->getColumnsFromAbraFlexi(['firma'], ['typDokl' => \AbraFlexi\Code::ensure($overpaymentType)], 'firma') as $overpayer) {
            $overpayers[(string) $overpayer['firma']] = new \AbraFlexi\Adresar(new \AbraFlexi\Code($overpayer['firma']), ['autoload' => false]);
        }

        return $overpayers;
    }

    public function useOverpayment(\AbraFlexi\Adresar $company, string $overpaymentType): void
    {
        $invoices = $this->getInvoicesToProcess(['firma' => $company]);
        $invoice = new FakturaVydana();

        foreach ($invoices as $invoiceData) {
            $invoice->setData($invoiceData);
            $invoice->performAction('uhrad-preplatky');

            if ($invoice->lastResponseCode === 201) {
                $this->addStatusMessage(sprintf(_('Invoice %s: attempted payment of overpayments'), $invoiceData['kod'] ?? $invoiceData['id']), 'debug');
            }
        }
    }

    /**
     * Convert a partial bank payment to a credit (Zavazek) instead of marking the invoice
     * as partially paid. The invoice stays fully open; the Zavazek can later be applied
     * via the 'uhrad-preplatky' action.
     *
     * @return int 1 on success, 0 on failure
     */
    protected function convertPartialPaymentToCredit(FakturaVydana $invoice, Banka $payment, string $creditType): int
    {
        $prijataCastka = (float) $payment->getDataValue('sumCelkem');
        $zavazek = new \AbraFlexi\Zavazek(null, $this->config);

        $zavazek->insertToAbraFlexi([
            'typDokl' => \AbraFlexi\Code::ensure($creditType),
            'firma' => $invoice->getDataValue('firma'),
            'sumCelkem' => $prijataCastka,
            'mena' => $payment->getDataValue('mena'),
            'datVyst' => $payment->getDataValue('datVyst'),
            'varSym' => $payment->getDataValue('varSym'),
            'popis' => sprintf(
                _('Partial payment credit for invoice %s'),
                $invoice->getRecordIdent(),
            ),
        ]);

        if ($zavazek->lastResponseCode !== 201) {
            $this->addStatusMessage(
                sprintf(_('Failed to create credit for partial payment %s'), $payment->getRecordIdent()),
                'error',
            );

            return 0;
        }

        $this->addStatusMessage(
            sprintf(
                _('Partial payment %s %s converted to credit %s'),
                $prijataCastka,
                \AbraFlexi\Functions::uncode((string) $payment->getDataValue('mena')),
                $zavazek->getRecordIdent(),
            ),
            'success',
        );

        $this->banker->insertToAbraFlexi([
            'id' => $payment->getMyKey(),
            'sparovani' => [
                'uhrazovanaFak' => 'zavazek/'.$zavazek->getMyKey(),
                'uhrazovanaFak@type' => 'zavazek',
                'zbytek' => 'ne',
            ],
        ]);

        return $this->banker->lastResponseCode === 201 ? 1 : 0;
    }

    /**
     * Match issued invoices to unmatched incoming payments using exactly one
     * identifying field (variable symbol, specific symbol, or bank account
     * number). Overpay/underpay are never auto-resolved here -
     * settleInvoice()/issuedInvoiceMatchByBank() keep their existing
     * behavior; this only adds report-level visibility.
     *
     * @param string        $paymentField    field on the payment row used to find candidates ('varSym'|'specSym'|'buc')
     * @param callable      $candidateFinder function(array $paymentData): array
     * @param null|callable $hasIdentifier   function(array $paymentData): bool, decides whether a payment
     *                                       carries the identifier this pass matches on; defaults to a
     *                                       non-empty check on $paymentField. The account-number matcher
     *                                       overrides this, since foreign payments carry no buc/smerKod
     *                                       at all - only an IBAN.
     *
     * @return array{matched: string[], unmatched: string[], multiple: string[], overpaid: string[], underpaid: string[], duplicate_buc: array<string, array{companies: array<array{kod: string, nazev: string}>, documents: string[]}>}
     */
    private function matchIssuedInvoicesBySingleField(string $paymentField, callable $candidateFinder, ?callable $hasIdentifier = null): array
    {
        $matched = [];
        $unmatched = [];
        $multiple = [];
        $overpaid = [];
        $underpaid = [];
        $this->duplicateBucs = [];

        $hasIdentifier ??= static function (array $paymentData) use ($paymentField) {
            return !empty($paymentData[$paymentField]);
        };

        $payments = $this->getPaymentsToProcess($this->daysBack, 'in');
        $this->addStatusMessage(sprintf(_('%d payments to process'), \count($payments)), 'info');

        foreach ($payments as $paymentData) {
            if (!$hasIdentifier($paymentData)) {
                continue;
            }

            $identifier = $paymentData[$paymentField] ?? '';
            $identifier = $identifier !== '' ? $identifier : ($paymentData['iban'] ?? '');

            $this->banker->dataReset();
            $this->banker->setData($paymentData);

            $invoices = $candidateFinder($paymentData);

            if (empty($invoices)) {
                $this->addStatusMessage(sprintf(_('No invoice found for %s: %s'), $paymentField, $identifier), 'warning');
                $unmatched[] = $paymentData['kod'] ?? '';

                continue;
            }

            if (\count($invoices) > 1) {
                $this->addStatusMessage(sprintf(_('Multiple invoices found for %s: %s'), $paymentField, $identifier), 'warning');

                foreach ($invoices as $invoiceID => $invoiceData) {
                    $multiple[] = $invoiceData['kod'] ?? $invoiceID;
                }
            }

            $payment = new Banka($paymentData, $this->config);
            $foundMatch = false;

            foreach ($invoices as $invoiceID => $invoiceData) {
                $paid = (float) $paymentData['sumCelkem'];
                $owed = (float) $invoiceData['zbyvaUhradit'];

                if ($paid > $owed) {
                    $overpaid[] = $invoiceData['kod'] ?? $invoiceID;
                } elseif ($paid < $owed) {
                    $underpaid[] = $invoiceData['kod'] ?? $invoiceID;
                }

                if ($this->issuedInvoiceMatchByBank($invoiceData, $payment)) {
                    $matched[] = $invoiceData['kod'] ?? $invoiceID;
                    $foundMatch = true;

                    break;
                }
            }

            if (!$foundMatch) {
                $unmatched[] = $paymentData['kod'] ?? '';
            }
        }

        return ['matched' => $matched, 'unmatched' => $unmatched, 'multiple' => $multiple, 'overpaid' => $overpaid, 'underpaid' => $underpaid, 'duplicate_buc' => $this->duplicateBucs];
    }

    /**
     * Find issued invoice candidates matching a payment's variable symbol.
     */
    private function findInvoiceCandidatesByVarSym(array $paymentData): array
    {
        return $this->findInvoice(['varSym' => (int) $paymentData['varSym'], self::INVOICE_TYPE_FILTER]);
    }

    /**
     * Find issued invoice candidates matching a payment's specific symbol.
     */
    private function findInvoiceCandidatesBySpecSym(array $paymentData): array
    {
        return $this->findInvoice(['specSym' => $paymentData['specSym'], self::INVOICE_TYPE_FILTER]);
    }

    /**
     * Find issued invoice candidates matching a payment's bank account number,
     * either directly on the invoice or via the company the account is
     * registered to (mirrors the buc fallback branch in findInvoices()).
     *
     * Domestic payments carry a plain account number (buc) + bank code
     * (smerKod); the account number alone is not unique across banks, so
     * candidates whose recorded smerKod conflicts with the payment's are
     * filtered out (documents with no smerKod on file are kept, to stay
     * compatible with older/incomplete data). Foreign payments carry no
     * buc/smerKod at all, only an IBAN, which already fully identifies the
     * bank and account on its own.
     */
    private function findInvoiceCandidatesByAccountNo(array $paymentData): array
    {
        if (!empty($paymentData['buc'])) {
            $invoices = $this->findInvoice(['buc' => $paymentData['buc'], self::INVOICE_TYPE_FILTER]);
            $address = $this->bucToAddress($paymentData['buc'], $paymentData);

            if (\strlen((string) $address)) {
                $invoicesForBuc = $this->findInvoice(['firma' => $address, self::INVOICE_TYPE_FILTER]);
                self::unifyInvoices($invoicesForBuc, $invoices);
            }

            return self::filterByMatchingBankCode($invoices, $paymentData['smerKod'] ?? null);
        }

        if (empty($paymentData['iban'])) {
            return [];
        }

        $iban = self::normalizeIban($paymentData['iban']);
        $invoices = $this->findInvoice(['iban' => $iban, self::INVOICE_TYPE_FILTER]);
        $address = $this->ibanToAddress($iban, $paymentData);

        if (\strlen((string) $address)) {
            $invoicesForIban = $this->findInvoice(['firma' => $address, self::INVOICE_TYPE_FILTER]);
            self::unifyInvoices($invoicesForIban, $invoices);
        }

        return $invoices;
    }

    /**
     * Bank-imported payment records commonly carry IBAN formatted with spaces
     * (e.g. "CZ69 0300 0000 0002 7998 2653"), while invoices are typically
     * entered without them - strip whitespace so both sides compare equal.
     *
     * @param string $iban
     */
    private static function normalizeIban($iban): string
    {
        return preg_replace('/\s+/', '', (string) $iban);
    }

    /**
     * Drop candidate documents whose recorded bank code (smerKod) conflicts
     * with the expected one - keeps documents with no smerKod on file, since
     * an empty value never actually identified a bank.
     *
     * @param null|string $expectedSmerKod
     */
    private static function filterByMatchingBankCode(array $documents, $expectedSmerKod): array
    {
        // smerKod is a relation field: AbraFlexi returns it as an AbraFlexi\Relation
        // object (never null) even when unset, so empty()/null checks on the raw
        // value are unreliable - always normalize to its string form first.
        $expectedSmerKod = (string) ($expectedSmerKod ?? '');

        if ($expectedSmerKod === '') {
            return $documents;
        }

        return array_filter($documents, static function ($documentData) use ($expectedSmerKod) {
            $documentSmerKod = (string) ($documentData['smerKod'] ?? '');

            return $documentSmerKod === '' || $documentSmerKod === $expectedSmerKod;
        });
    }

    /**
     * Remember a bank account number that is registered to more than one
     * address, together with the companies it is assigned to and the
     * document(s) that were being processed when the ambiguity was hit, so
     * the report can point directly at the data inconsistency in AbraFlexi.
     *
     * @param array<array{firma: string}> $accountsRaw
     */
    private function recordDuplicateBuc(string $buc, array $accountsRaw, string $document = ''): void
    {
        if (!\array_key_exists($buc, $this->duplicateBucs)) {
            $addressBook = new \AbraFlexi\Adresar(null, $this->config);
            $companies = [];
            $seen = [];

            foreach ($accountsRaw as $row) {
                $code = (string) ($row['firma'] ?? '');

                if ($code === '' || \array_key_exists($code, $seen)) {
                    continue;
                }

                $seen[$code] = true;
                $name = $code;

                try {
                    $companyRows = $addressBook->getColumnsFromAbraFlexi(['kod', 'nazev'], ['id' => $code]);

                    if (!empty($companyRows)) {
                        $name = (string) ($companyRows[0]['nazev'] ?? $code);
                    }
                } catch (\AbraFlexi\Exception $exc) {
                    // keep company code as fallback name when the lookup fails
                }

                $companies[] = ['kod' => $code, 'nazev' => $name];
            }

            $this->duplicateBucs[$buc] = ['companies' => $companies, 'documents' => []];
        }

        if ($document !== '' && !\in_array($document, $this->duplicateBucs[$buc]['documents'], true)) {
            $this->duplicateBucs[$buc]['documents'][] = $document;
        }
    }
}
