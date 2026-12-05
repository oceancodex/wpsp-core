<?php

namespace WPSPCORE\App\Http\Requests;

use Illuminate\Foundation\Auth\EmailVerificationRequest as Request;

class EmailVerificationRequest extends Request {

	/**
	 * Determine if the user is authorized to make this request.
	 *
	 * @return bool
	 */
	public function authorize() {
		// Dùng kiểm tra của Laravel: {id} phải là user đang đăng nhập và {hash} khớp sha1(email).
		// Không được trả true vô điều kiện: sẽ cho phép xác thực email của người khác.
		return parent::authorize();
	}

}
