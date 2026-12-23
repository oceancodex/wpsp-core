<?php

namespace WPSPCORELITE\App;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;

class Application extends \Illuminate\Foundation\Application {

	/** Bản LITE truyền thẳng $argv. */
	public function handleCommand(InputInterface|array|null $input = null) {
		return parent::handleCommand($input instanceof InputInterface ? $input : new ArgvInput($input));
	}

}
