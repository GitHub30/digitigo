<?php /** @var string $label @var string $name @var array<string,string> $options @var string $selected */ ?>
<label><?= $label ?>
  <select name="<?= $name ?>">
    <option value="">すべて</option>
<?php foreach ($options as $value => $text) : ?>
    <option value="<?= $this->e($value) ?>"<?= (string) $value === $selected ? ' selected' : '' ?>><?= $this->e($text) ?></option>
<?php endforeach ?>
  </select>
</label>
