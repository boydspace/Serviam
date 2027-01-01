<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
// Match the wide Serviam Mobile Brand panel. Keep the artwork local to the tablet.
?>
<main class="kiosk-welcome">
    <div class="kiosk-brand">
        <div>
            <svg aria-hidden="true" width="61" height="74" viewBox="0 0 44 54" fill="none" stroke="#f5ce84" stroke-width="2.4">
                <path d="M2 52V23Q2 10 22 2Q42 10 42 23V52ZM2 40Q14 40 22 49Q30 40 42 40"/>
                <path d="M22 13V39M11 22H33" stroke-width="3.2"/>
            </svg>
            <strong>Serviam</strong>
            <small>Ministry scheduling</small>
        </div>
        <svg class="kiosk-church" aria-hidden="true" viewBox="0 0 440 182" preserveAspectRatio="xMidYMax slice" fill="#132c4d">
            <circle cx="305" cy="124" r="50" fill="#e7b979"/>
            <circle cx="305" cy="124" r="57" stroke="#f5ce84" stroke-opacity=".48" fill="none"/>
            <path d="M0 105Q50 84 116 107T247 118Q346 127 440 76V182H0Z" fill="#70819a"/>
            <path d="M0 132Q102 92 189 132T440 106V182H0Z" fill="#3d597b"/>
            <path d="M0 118Q72 149 153 140Q260 127 359 156L440 137V182H0Z" fill="#223f63"/>
            <path d="M146 148V123L176 104V86L183 80Q184 57 208 46V39H216V46Q240 57 241 80L248 86V107L277 122V153Z"/>
            <path d="M211 42V25M205 31H219M160 82V57M155 63H165" stroke="#f5ce84" stroke-width="1.8"/>
            <path d="M148 137V91H145L160 68L175 91H172V137Z"/>
            <path d="M180 81H244M174 89H250M147 93H173M175 109H249M212 47Q196 59 196 80M212 47Q228 59 228 80" stroke="#ab9b81" stroke-width="1.1" fill="none"/>
            <?php foreach ([155,162,184,201,218,235] as $x) : ?>
                <path fill="#f5ce84" d="M<?= $x ?> 103v-6a2 2 0 0 1 4 0v6z"/>
            <?php endforeach; ?>
            <path d="M181 141V121L212 109L243 121V141M180 122H244" stroke="#ab9b81" stroke-width="1.2"/>
            <path d="M206 146V134A6 6 0 0 1 218 134V146" fill="#f5ce84"/>
            <?php foreach ([[32,146,45],[65,148,29],[110,149,52],[124,142,36],[292,153,36],[309,150,53],[383,139,44],[400,138,32]] as [$x,$y,$h]) : ?>
                <path d="M<?= $x ?> <?= $y ?>q-10 0 0 -<?= $h ?>q10 <?= $h ?> 0 <?= $h ?>"/>
            <?php endforeach; ?>
            <path d="M0 132Q64 153 151 142T303 145Q354 150 440 121V182H0Z"/>
            <path stroke="#f5ce84" stroke-width="1.3" fill="none" d="M71 70q6-2 9 4q3-6 9-5M94 57q4-1 7 3q2-4 7-3M357 48h8m-4-4v8M45 36h6m-3-3v6"/>
            <path stroke="#ffeac7" stroke-width="2.2" stroke-linecap="round" d="M128 32h.1M270 51h.1M392 69h.1M56 91h.1M337 25h.1M20 72h.1"/>
        </svg>
    </div>
    <div class="kiosk-start">
        <?php if ($demo) : ?><small>Practice mode</small><?php endif; ?>
        <h1>Welcome</h1>
        <p><?= esc_html(trim($branding['parish_name']??'') ?: get_bloginfo('name')) ?></p>
        <a href="<?= esc_url(kiosk_services_url($demo)) ?>">Service check-in
            <svg aria-hidden="true" width="26" height="26" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none"><path d="M3 12H21M13 4L21 12L13 20"/></svg>
        </a>
    </div>
</main>
