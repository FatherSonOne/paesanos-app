<?php defined('ABSPATH') || exit; ?>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="color:rgb(24,24,24);font-family:&quot;Times New Roman&quot;;font-size:medium;background:rgb(238,238,238)">
<tbody>
<tr>
<td align="center" style="padding:24px 12px">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;table-layout:fixed;background:rgb(250,250,250);border:1px solid rgb(217,217,217)">
<tbody>
<tr>
<td align="center" bgcolor="#181818" style="padding:26px 20px;background:rgb(24,24,24);color:rgb(250,250,250);font-family:Exo,Arial,Helvetica,sans-serif;font-size:24px;line-height:30px;font-weight:700">
<img src="https://paesanositalian.com/wp-content/uploads/2024/04/Paesanos_Italian_log_WHITE-09-768x227.png" width="286" height="85" alt="Paesano’s Italian Restaurant" style="display: block; width: 286px; max-width: 100%; height: auto; margin: 0px auto; border: 0px; font-size: 22px; line-height: 28px;">
</td>
</tr>
<tr>
<td style="padding:28px 24px;font-family:Roboto,Arial,Helvetica,sans-serif;font-size:16px;line-height:25px">
<h1 style="margin:0px 0px 16px;font-family:Exo,Arial,Helvetica,sans-serif;font-size:28px;line-height:34px">
<?= esc_html($heading) ?>
</h1>
<p style="margin:0 0 18px">
<?= esc_html($intro) ?>
</p>
<?php if ($details !== '') : ?>
<p>
<strong>
<?= esc_html($details) ?>
</strong>
</p>
<?php endif; ?>
<?php if ($request) : ?>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0px 0px 18px">
<tbody>
<tr>
<td align="center" bgcolor="#fafafa" style="background-image:initial;background-position:initial;background-size:initial;background-repeat:initial;background-origin:initial;background-clip:initial;border:2px solid rgb(24,24,24);border-radius:30px">
<a href="<?= esc_url($url) ?>" style="display:inline-block;padding:12px 20px;color:rgb(24,24,24);background-image:initial;background-position:initial;background-size:initial;background-repeat:initial;background-origin:initial;background-clip:initial;border-radius:30px;font-family:Montserrat,Arial,Helvetica,sans-serif;font-weight:700;font-size:14px;line-height:20px;letter-spacing:0.5px;text-transform:uppercase;text-decoration:none"><?= esc_html($button) ?></a>
</td>
</tr>
</tbody>
</table>
<?php endif; ?>
<p style="margin:0 0 16px">
<?= esc_html($policy) ?>
</p>
<p style="margin:0px 0px 18px">If you have a question about your reservation or need to update your headcount, please reply to this email.</p>
<p style="margin:0px">Thank you,<br>
<strong>Paesano’s Italian</strong>
</p>
</td>
</tr>
<?php if ($request) : ?>
<tr>
<td style="padding:14px 24px;border-top:1px solid rgb(221,221,221);font-family:Roboto,Arial,Helvetica,sans-serif;color:rgb(65,65,65);font-size:12px;line-height:18px;word-break:break-word">If the button doesn’t open, copy this secure Stripe link into your browser.<br>
<a href="<?= esc_url($url) ?>" style="color:rgb(24,24,24);word-break:break-word">
<?= esc_url($url) ?>
</a>
</td>
</tr>
<?php endif; ?>
</tbody>
</table>
</td>
</tr>
</tbody>
</table>
