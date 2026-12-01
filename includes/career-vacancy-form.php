<?php
/** Admin → Careers: the form for one vacancy ($form), new or existing. */
?>
<form method="post" class="form-grid" style="margin-top:.6rem"><?= csrf_field() ?>
    <input type="hidden" name="do" value="vacancy_save"><input type="hidden" name="vacancy_id" value="<?= (int) $form['id'] ?>">
    <div class="field"><label>Job title</label><input class="input" name="title" value="<?= e((string) $form['title']) ?>" required placeholder="e.g. Sales Consultant"></div>
    <div class="field"><label>Department <span class="help">(optional)</span></label><input class="input" name="department" value="<?= e((string) $form['department']) ?>" placeholder="e.g. Sales, Yard, Admin, Finance"></div>
    <div class="field"><label>Where</label><input class="input" name="location" value="<?= e((string) $form['location']) ?>"></div>
    <div class="field"><label>Type</label><input class="input" name="job_type" list="vacTypes" value="<?= e((string) $form['job_type']) ?>">
        <datalist id="vacTypes"><option value="Permanent"><option value="Contract"><option value="Part-time"><option value="Commission only"><option value="Internship"></datalist></div>
    <div class="field"><label>Pay <span class="help">(optional, shown)</span></label><input class="input" name="pay" value="<?= e((string) $form['pay']) ?>" placeholder="e.g. R4 800 basic + 8–10% commission"></div>
    <div class="field"><label>Applications close <span class="help">(optional)</span></label><input class="input" type="date" name="closes_on" value="<?= e((string) $form['closes_on']) ?>"></div>
    <div class="field field-full"><label>One line about the role</label><input class="input" name="summary" maxlength="255" value="<?= e((string) $form['summary']) ?>"></div>
    <div class="field field-full"><label>About the role <span class="help">(a short paragraph or two, shown on the role's own page)</span></label><textarea class="textarea" name="description" rows="4"><?= e((string) ($form['description'] ?? '')) ?></textarea></div>
    <div class="field"><label>What you will do <span class="help">(one per line)</span></label><textarea class="textarea" name="duties" rows="5"><?= e((string) $form['duties']) ?></textarea></div>
    <div class="field"><label>What you need <span class="help">(one per line)</span></label><textarea class="textarea" name="requirements" rows="5"><?= e((string) $form['requirements']) ?></textarea></div>
    <div class="field"><label>Nice to have <span class="help">(one per line, optional)</span></label><textarea class="textarea" name="nice" rows="3"><?= e((string) ($form['nice_to_have'] ?? '')) ?></textarea></div>
    <div class="field"><label>Places</label><input class="input" type="number" min="1" max="10000" name="places" value="<?= (int) ($form['places'] ?? 30) ?>">
        <span class="help">How many applicants this role takes. Declined and closed applications free their place.</span></div>
    <div class="field"><label>Order on the page</label><input class="input" type="number" name="sort_order" value="<?= (int) $form['sort_order'] ?>"></div>
    <label class="check field"><input type="checkbox" name="is_open" value="1"<?= (int) $form['is_open'] ? ' checked' : '' ?>> Show on the Careers page</label>
    <div class="field field-full"><button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-floppy-disk"></i> <?= (int) $form['id'] ? 'Save vacancy' : 'Add vacancy' ?></button></div>
</form>
