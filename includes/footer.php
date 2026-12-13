<?php
/**
 * Shared Page Footer & Scripts
 */

declare(strict_types=1);
?>
    </main>

    <footer class="luxe-footer d-flex flex-wrap justify-content-between align-items-center gap-2 no-print">
      <div>
        &copy; <?= date('Y') ?> <strong><?= e($companySettings['company_name'] ?? 'Verdant Luxe Enterprises') ?></strong> · Forest Luxe HRMS
      </div>
      <div>
        Timezone: <span class="fw-semibold"><?= e($companySettings['timezone'] ?? 'Asia/Kolkata') ?></span>
      </div>
    </footer>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= e(url('assets/js/script.js')) ?>"></script>
<?php if (!empty($extraScripts)) echo $extraScripts; ?>
</body>
</html>
