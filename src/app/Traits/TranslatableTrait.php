<?php

namespace WPSPCORE\App\Traits;

/**
 * Câu chữ trong các class không có Funcs. Mặc định là tiếng Anh; plugin truyền hàm dịch của mình qua translateUsing().
 */
trait TranslatableTrait {

	protected ?\Closure $translator = null;

	/** @param \Closure $translator fn(string $text, array $replaces): string */
	public function translateUsing(\Closure $translator): static {
		$this->translator = $translator;

		return $this;
	}

	protected function trans(string $text, array $replaces = []): string {
		if ($this->translator) {
			return ($this->translator)($text, $replaces);
		}

		foreach ($replaces as $name => $value) {
			$text = str_replace(':' . $name, (string)$value, $text);
		}

		return $text;
	}

}