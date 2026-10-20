<?php
// On-site support Job Report — rendered to PDF by JobReport2PDF
$user = $ticket->getOwner();
$org = $user ? $user->getOrganization() : null;
?>
<html>
<head>
    <style type="text/css">
@page {
    header: html_def;
    footer: html_def;
    margin: 15mm;
    margin-top: 30mm;
    margin-bottom: 22mm;
}
.logo {
    max-width: 220px;
    max-height: 71px;
    width: auto;
    height: auto;
    margin: 0;
}
h1 { font-size: 20pt; margin: 0 0 1mm; }
h2 {
    font-size: 13pt;
    margin: 7mm 0 2mm;
    border-bottom: 0.3mm solid #333;
    padding-bottom: 1mm;
}
p.subtitle { margin: 0 0 2mm; }
table.meta-data { width: 100%; border-collapse: collapse; }
table.meta-data th,
table.meta-data td {
    border: 0.2mm solid #999;
    padding: 2mm 3mm;
    text-align: left;
    vertical-align: top;
}
table.meta-data th { width: 25%; background: #f0f0f0; font-weight: bold; }
.workbox {
    border: 0.2mm solid #999;
    min-height: 55mm;
    padding: 3mm;
}
table.sign { width: 100%; margin-top: 10mm; border-collapse: collapse; }
table.sign td {
    width: 50%;
    padding: 16mm 4mm 2mm;
    border-bottom: 0.2mm solid #333;
    text-align: center;
}
.faded { color: #666; }
div.hr {
    border-top: 0.2mm solid #bbb;
    margin: 0.5mm 0;
    font-size: 0.0001em;
}
    </style>
</head>
<body>

<htmlpageheader name="def" style="display:none">
<?php if ($logo = $cfg->getClientLogo()) { ?>
    <img src="cid:<?php echo $logo->getKey(); ?>" class="logo"/>
<?php } ?>
    <div class="hr">&nbsp;</div>
    <table width="100%"><tr>
        <td class="flush-left"><?php echo (string) $ost->company; ?></td>
        <td class="flush-right"><?php echo Format::daydatetime(Misc::gmtime()); ?></td>
    </tr></table>
</htmlpageheader>

<htmlpagefooter name="def" style="display:none">
    <div class="hr">&nbsp;</div>
    <table width="100%"><tr>
        <td class="flush-left"><?php echo sprintf(__('Job Report &mdash; Ticket #%s'),
            $ticket->getNumber()); ?></td>
        <td class="flush-right"><?php echo __('Page'); ?> {PAGENO}</td>
    </tr></table>
</htmlpagefooter>

<div>&nbsp;</div>
<h1><?php echo __('Job Report'); ?></h1>
<p class="subtitle faded"><?php echo __('On-site support activity report'); ?></p>

<h2><?php echo __('Ticket'); ?></h2>
<table class="meta-data">
    <tr>
        <th><?php echo __('Ticket Number'); ?></th>
        <td>#<?php echo $ticket->getNumber(); ?></td>
        <th><?php echo __('Report Date'); ?></th>
        <td><?php echo Format::datetime(Misc::gmtime()); ?></td>
    </tr>
    <tr>
        <th><?php echo __('Subject'); ?></th>
        <td colspan="3"><?php echo Format::htmlchars($ticket->getSubject()); ?></td>
    </tr>
    <tr>
        <th><?php echo __('Opened'); ?></th>
        <td><?php echo Format::datetime($ticket->getCreateDate()); ?></td>
        <th><?php echo __('Technician'); ?></th>
        <td><?php echo Format::htmlchars($ticket->getAssigned() ?: $thisstaff->getName()); ?></td>
    </tr>
</table>

<h2><?php echo __('Customer Information'); ?></h2>
<table class="meta-data">
    <tr>
        <th><?php echo __('Organization'); ?></th>
        <td><?php echo $org ? Format::htmlchars($org->getName()) : '&mdash;'; ?></td>
        <th><?php echo __('Domain'); ?></th>
        <td><?php echo $org && $org->get('domain')
            ? Format::htmlchars($org->get('domain')) : '&mdash;'; ?></td>
    </tr>
    <tr>
        <th><?php echo __('Contact Point'); ?></th>
        <td><?php echo Format::htmlchars($ticket->getOwner()->getName()); ?></td>
        <th><?php echo __('Phone'); ?></th>
        <td><?php echo $ticket->getPhoneNumber()
            ? Format::htmlchars($ticket->getPhoneNumber()) : '&mdash;'; ?></td>
    </tr>
    <tr>
        <th><?php echo __('Email'); ?></th>
        <td colspan="3"><?php echo Format::htmlchars($ticket->getEmail()); ?></td>
    </tr>
</table>

<h2><?php echo __('Work Performed'); ?></h2>
<div class="workbox">&nbsp;</div>

<h2><?php echo __('Signatures'); ?></h2>
<table class="sign">
    <tr>
        <td><?php echo __('Customer / Contact Point'); ?></td>
        <td><?php echo __('Technician'); ?></td>
    </tr>
    <tr>
        <td class="faded"><?php echo __('Name &amp; Date'); ?></td>
        <td class="faded"><?php echo __('Name &amp; Date'); ?></td>
    </tr>
</table>

</body>
</html>
