# UBL and Peppol

Faktura does not run its own Peppol access point. It produces the UBL format that
Peppol uses and lets the user download it. Sending through a third-party
access point can be added once there is demand.

Peppol is not mandatory in Austria or Germany. Faktura already covers the
existing obligations with ZUGFeRD, XRechnung (CII) and ebInterface.

## What is built

`OCA\Faktura\EInvoice\UblXmlBuilder` maps the frozen `InvoiceData` of a
finalized document to UBL 2.1:

| Profile | CustomizationID |
|---|---|
| `peppol` | `urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0` |
| `xrechnung` | `urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0` |

Both use the Peppol billing process `urn:fdc:peppol.eu:2017:poacc:billing:01:1.0`.
Invoices become `Invoice` (380), corrections `CreditNote` (381) with positive
amounts and a `BillingReference` to the corrected invoice, as in the CII export.

`GET /api/companies/{companyId}/documents/{id}/ubl?profile=peppol|xrechnung`
returns the file (`RE-2026-0001.peppol.xml`), generated on demand and not
archived. With `check=1` it only answers whether the file can be built; the
editor uses that to show missing data instead of an error page. The editor
offers the Peppol file for every finalized invoice and correction.

## Electronic addresses (BT-34, BT-49)

Peppol needs an endpoint ID for seller and buyer. Company and customer have a
field "Peppol ID" in the form `<scheme>:<id>`, e.g. `9915:ATU12345678`
(Austrian VAT ID), `0204:<Leitweg-ID>` (German authorities), `0088:<GLN>`.
When it is empty, the ID is derived from the VAT ID for AT (9915), DE (9930),
BE (9925), NL (9944), FR (9957) and LU (9938). XRechnung additionally accepts
the e-mail address (`EM`). The Peppol ID is part of the snapshot only when
set, so older documents keep their content hash.

## Other mapping notes

- Peppol allows one document note (PEPPOL-EN16931-R002): intro, closing text
  and the small business note are joined.
- Buyer reference (BT-10): Peppol requires it or an order reference; without
  one, the contact person, customer number or customer name is used.
- Line discounts become a price allowance (net price = gross price minus
  allowance, PEPPOL-EN16931-R046).
- SEPA direct debit: payment means 59, mandate and debtor IBAN, creditor ID
  as seller identifier with scheme `SEPA`.
- Small businesses without VAT ID: tax number as seller identifier (BT-29)
  and tax registration (BT-32, scheme `TAX`).

## Validation

There is no UBL schema check at runtime. The unit tests write samples to
`build/samples/` (XRechnung UBL) and `build/samples/peppol/` (Peppol BIS).
CI validates them with the KoSIT validator, using the XRechnung
configuration and the Peppol BIS configuration
(`itplr-kosit/validator-configuration-bis`):

    composer test:unit
    build-tools/validate-kosit.sh validator.jar xrechnung-config
    build-tools/validate-kosit.sh validator.jar bis-config peppol
