<?php

namespace WPSPCORELITE\App\Auth\Access;

use Illuminate\Container\Container;

/**
 * Gate của Laravel cùng các phần mở rộng của bản LITE.
 */
class Gate extends \Illuminate\Auth\Access\Gate {

	/** @var callable|null */
	protected $policyResolver = null;

	public function __construct(?\Illuminate\Contracts\Container\Container $container = null, ?callable $userResolver = null, ...$arguments) {
		parent::__construct(
			$container ?? Container::getInstance(),
			$userResolver ?? fn() => is_user_logged_in() ? wp_get_current_user() : null,
			...$arguments
		);
	}

	public function forUser($user) {
		$gate = parent::forUser($user);

		$gate->policyResolver = $this->policyResolver;

		return $gate;
	}

	public function setUserResolver(callable $userResolver): static {
		$this->userResolver = $userResolver;
		return $this;
	}

	/** Tự khởi tạo Policy: resolvePoliciesUsing(fn($class) => new $class(...)). */
	public function resolvePoliciesUsing(callable $resolver): static {
		$this->policyResolver = $resolver;
		return $this;
	}

	public function resolvePolicy($class) {
		if (is_object($class)) {
			return $class;
		}

		return $this->policyResolver ? ($this->policyResolver)($class) : parent::resolvePolicy($class);
	}

	/** Bật / tắt việc hỏi capability WordPress khi không có Policy hay Gate::define(). */
	public function withCapabilityFallback(bool $enabled = true): static {
		$this->container['config']->set('auth.capability_fallback', $enabled);
		return $this;
	}

	public function raw($ability, $arguments = []) {
		$result = parent::raw($ability, $arguments);
		$prefix = $this->container['funcs']->_getAppShortName();

		return $prefix
			? apply_filters($prefix . '_gate_result', $result, $ability, $arguments, $this->resolveUser(), $this)
			: $result;
	}

	/**
	 * Tên Policy có thể có của model, theo thứ tự ưu tiên của bản LITE:
	 * UsersModel → UsersModelPolicy, UsersPolicy, trong config('auth.policy_namespaces') trước rồi tới các namespace Policies.
	 */
	protected function guessPolicyName($class) {
		if ($this->guessPolicyNamesUsingCallback) {
			return parent::guessPolicyName($class);
		}

		$basename = class_basename($class);
		$names    = [$basename . 'Policy'];
		if (str_ends_with($basename, 'Model') && $basename !== 'Model') {
			$names[] = substr($basename, 0, -5) . 'Policy';
		}

		$namespaces   = array_map(fn($ns) => trim((string)$ns, '\\'), (array)$this->container['config']->get('auth.policy_namespaces', []));
		$namespaces[] = $this->container['funcs']->_getRootNamespace() . '\\App\\Policies';

		$candidates = [];
		foreach ($namespaces as $namespace) {
			foreach ($names as $name) {
				$candidates[] = $namespace . '\\' . $name;
			}
		}

		return array_merge($candidates, parent::guessPolicyName($class));
	}

	/** Mô tả Gate sẽ kiểm tra bằng gì (để debug). */
	public function explain($ability, $arguments = []): string {
		$first  = is_array($arguments) ? ($arguments[0] ?? null) : $arguments;
		$policy = (is_object($first) || (is_string($first) && class_exists($first))) ? $this->getPolicyFor($first) : null;

		return match (true) {
			$policy !== null     => 'Policy: ' . get_class($policy) . '::' . $ability . '()',
			$this->has($ability) => "Gate::define('" . $ability . "')",
			default              => "Capability: user_can('" . $ability . "')",
		};
	}

}
