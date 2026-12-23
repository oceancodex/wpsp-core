<?php

namespace WPSPCORELITE\App\Validation;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator as LaravelTranslator;

class Factory extends \Illuminate\Validation\Factory {

	/** Bản LITE cho phép new Factory() không tham số. */
	public function __construct(?Translator $translator = null, ?Container $container = null) {
		parent::__construct($translator ?? new LaravelTranslator(
			new FileLoader(new Filesystem(), dirname((new \ReflectionClass(LaravelTranslator::class))->getFileName()) . '/lang'),
			'en'
		), $container);
	}

}
