<?php
/** Admin → Careers: the form for one intake ($form), new or existing. */
?>
<form method="post" class="form-grid" style="margin-top:.6rem"><?= csrf_field() ?>
    <input type="hidden" name="do" value="intake_save"><input type="hidden" name="intake_id" value="<?= (int) $form['id'] ?>">
    <div class="field"><label>Name of the intake</label><input class="input" name="title" value="<?= e($form['title']) ?>" required></div>
    <div class="field"><label>Role</label><input class="input" name="role" value="<?= e($form['role']) ?>"></div>
    <div class="field field-full"><label>Where</label><input class="input" name="location" value="<?= e($form['location']) ?>"></div>
    <div class="field"><label>Applications open</label><input class="input" type="date" name="opens_on" value="<?= e($form['opens_on']) ?>"></div>
    <div class="field"><label>Applications close</label><input class="input" type="date" name="closes_on" value="<?= e($form['closes_on']) ?>"></div>
    <div class="field"><label>Places</label><input class="input" type="number" min="1" name="places" value="<?= (int) $form['places'] ?>"></div>
    <div class="field"><label>Successful leads for an interview</label><input class="input" type="number" min="1" max="20" name="leads_needed" value="<?= (int) $form['leads_needed'] ?>"></div>
    <div class="field field-full"><label>One line about this intake <span class="help">(optional, shown on the form)</span></label><input class="input" name="summary" value="<?= e((string) $form['summary']) ?>" placeholder="e.g. Interviews in Centurion or online in the first week of December"></div>
    <label class="check field-full"><input type="checkbox" name="is_open" value="1"<?= (int) $form['is_open'] ? ' checked' : '' ?>> Show on the Careers page between these dates</label>
    <div class="field field-full"><button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-floppy-disk"></i> <?= (int) $form['id'] ? 'Save intake' : 'Create intake' ?></button></div>
</form>
