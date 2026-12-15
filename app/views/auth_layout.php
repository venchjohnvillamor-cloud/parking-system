<?php

declare(strict_types=1);
?>
<main class="page-shell auth-app-page">
    <section class="auth-hero" aria-label="Welcome to ParkEase">
        <svg class="auth-parking-pattern" viewBox="0 0 320 240" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
            <defs>
                <pattern id="auth-parking-slots" width="112" height="92" patternUnits="userSpaceOnUse" patternTransform="rotate(-18)">
                    <g fill="none" stroke="#fff" stroke-width="1.5" opacity=".08">
                        <rect x="7" y="7" width="27" height="70" rx="3"/>
                        <rect x="40" y="7" width="27" height="70" rx="3"/>
                        <rect x="73" y="7" width="27" height="70" rx="3"/>
                    </g>
                    <rect x="7" y="7" width="27" height="70" rx="3" fill="#22c55e" fill-opacity=".12"/>
                    <rect x="73" y="7" width="27" height="70" rx="3" fill="#fbbf24" fill-opacity=".12"/>
                </pattern>
            </defs>
            <rect width="100%" height="100%" fill="url(#auth-parking-slots)"/>
        </svg>

        <a class="brand auth-brand auth-hero-brand" href="index.php" aria-label="ParkEase home">
            <span class="brand-mark" aria-hidden="true">P</span>
            <span>ParkEase<span class="brand-period">.</span></span>
        </a>

        <div class="auth-hero-copy">
            <p class="auth-hero-eyebrow"><?= h((string) $authHeroEyebrow) ?></p>
            <h1>Your parking, all in one place.</h1>
            <p><?= h((string) $authHeroCopy) ?></p>
        </div>

        <!-- Fixed figures and tile states below are an illustration, not live parking data. -->
        <aside class="auth-demo-card" aria-label="Illustration of parking availability">
            <div class="auth-demo-heading">
                <div>
                    <span class="auth-demo-kicker">LOT OVERVIEW</span>
                    <strong>Central Parking Building</strong>
                </div>
                <span class="auth-demo-tag">Illustration</span>
            </div>
            <div class="auth-demo-count">
                <strong>8</strong>
                <span>of 20 slots available</span>
            </div>
            <div class="auth-demo-progress" role="progressbar" aria-label="Illustrated slot availability" aria-valuenow="8" aria-valuemin="0" aria-valuemax="20">
                <span></span>
            </div>
            <div class="auth-demo-grid" role="img" aria-label="Illustrative grid of available, reserved, and occupied slots">
                <span class="is-available"></span><span class="is-occupied"></span><span class="is-available"></span><span class="is-reserved"></span><span class="is-available"></span>
                <span class="is-occupied"></span><span class="is-available"></span><span class="is-reserved"></span><span class="is-occupied"></span><span class="is-available"></span>
                <span class="is-available"></span><span class="is-occupied"></span><span class="is-available"></span><span class="is-available"></span><span class="is-reserved"></span>
                <span class="is-reserved"></span><span class="is-available"></span><span class="is-occupied"></span><span class="is-available"></span><span class="is-available"></span>
            </div>
        </aside>
    </section>

    <section class="auth-form-side" aria-label="<?= h((string) $authCardHeading) ?>">
        <div class="auth-form-card">
            <span class="auth-card-mark" aria-hidden="true">P</span>
            <h2><?= h((string) $authCardHeading) ?></h2>
            <p class="auth-card-subtitle"><?= h((string) $authCardSubtitle) ?></p>
            <?= $authFormMarkup ?>
        </div>
        <footer class="auth-footer">© ParkEase</footer>
    </section>
</main>
<script>
document.querySelectorAll('form[data-auth-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        const submitButton = form.querySelector('[data-auth-submit]');
        if (!submitButton || submitButton.disabled) {
            event.preventDefault();
            return;
        }

        submitButton.disabled = true;
        submitButton.setAttribute('aria-busy', 'true');
        submitButton.classList.add('is-loading');
    });
});
</script>
