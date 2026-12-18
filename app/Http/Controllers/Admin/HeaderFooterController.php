<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HeaderSetting;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HeaderFooterController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        abort_unless(
            $request->user()->hasAdminPermission('header.manage')
                || $request->user()->hasAdminPermission('footer.manage'),
            403,
            'Bạn không có quyền thực hiện chức năng này.'
        );

        if (! $request->user()->hasAdminPermission('header.manage')) {
            return redirect()->route('admin.footer.edit');
        }

        return view('admin.header.edit', ['settings' => HeaderSetting::current()]);
    }
}
