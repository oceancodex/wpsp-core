<?php

namespace WPSPCORELITE\App\Cache;

use Illuminate\Cache\FileStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Cache\TagSet;

/**
 * Driver "file" của bản LITE có tags(), còn của Laravel thì không.
 */
class TaggableFileStore extends FileStore {

	public function tags($names) {
		return new TaggedCache($this, new TagSet($this, is_array($names) ? $names : func_get_args()));
	}

}
