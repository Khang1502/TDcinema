<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_retired_inventory_admin_page_is_not_routable(): void
    {
        $this->assertFalse(Route::has('admin.inventory.index'));
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get('/admin/inventory')->assertNotFound();
    }

    public function test_admin_pages_keep_exactly_one_parent_menu_selected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $sections = [
            'movies' => 'Phim', 'genres' => 'Phim', 'banners' => 'Quản lý banner', 'cinema-corner' => 'Góc Điện Ảnh',
            'showtimes' => 'Suất chiếu', 'cinemas' => 'Hệ thống rạp', 'rooms' => 'Phòng chiếu',
            'seats' => 'Sơ đồ ghế', 'users' => 'Người dùng', 'gifts' => 'Quà tặng thành viên',
            'foods' => 'Dịch vụ & đồ ăn', 'promotions' => 'Khuyến mãi',
        ];
        foreach ($sections as $section => $label) {
            foreach (['index', 'create', 'edit'] as $page) {
                $this->assertActiveMenu("admin.{$section}.{$page}", $label);
            }
        }
        foreach ([
            'admin.dashboard' => 'Bảng điều khiển', 'admin.website.index' => 'Quản lý website',
            'admin.header-footer.index' => 'Header & Footer',
            'admin.staff-requests.index' => 'Yêu cầu',
            'admin.header.edit' => 'Header & Footer', 'admin.footer.edit' => 'Header & Footer',
            'admin.monthly-movies.index' => 'Phim',
            'admin.showtimes.schedule' => 'Lịch chiếu',
            'admin.tickets.index' => 'Quản lý vé', 'admin.tickets.create' => 'Quản lý vé', 'admin.tickets.show' => 'Quản lý vé',
            'admin.food-orders.index' => 'Quản lý bắp nước', 'admin.food-orders.create' => 'Quản lý bắp nước', 'admin.food-orders.show' => 'Quản lý bắp nước',
            'admin.seats.map' => 'Sơ đồ ghế', 'admin.membership.index' => 'Thành viên & quyền lợi',
            'admin.permissions.edit' => 'Phân quyền admin', 'admin.promotions.display' => 'Khuyến mãi',
            'admin.movies.archive' => 'Phim', 'admin.movies.archive.show' => 'Phim',
            'admin.payments.index' => 'Lịch sử thanh toán', 'admin.payments.show' => 'Lịch sử thanh toán',
            'admin.payment-methods.index' => 'Phương thức thanh toán', 'admin.payment-methods.create' => 'Phương thức thanh toán',
            'admin.payment-methods.edit' => 'Phương thức thanh toán',
        ] as $route => $label) $this->assertActiveMenu($route, $label);
    }

    public function test_adding_an_admin_account_keeps_the_permissions_menu_selected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->assertActiveMenu('admin.users.create', 'Phân quyền admin', ['admin_only' => 1]);
        $this->assertActiveMenu('admin.users.edit', 'Phân quyền admin', ['from' => 'permissions']);
    }

    public function test_ticket_and_food_management_share_one_navigation_group(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.view('admin.components.sidebar')->render());
        $xpath = new DOMXPath($document);
        $groups = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " sidebar-group ")][p[normalize-space()="Vé & check-in"]]');
        $this->assertCount(1, $groups);
        $links = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " sidebar-link ")]', $groups->item(0));
        $this->assertCount(2, $links);
        $this->assertStringContainsString('Quản lý vé', $links->item(0)->textContent);
        $this->assertSame(route('admin.tickets.index'), $links->item(0)->getAttribute('href'));
        $this->assertStringContainsString('Quản lý bắp nước', $links->item(1)->textContent);
        $this->assertSame(route('admin.food-orders.index'), $links->item(1)->getAttribute('href'));
    }

    public function test_monthly_movies_and_genres_are_accessed_from_movies_page(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.view('admin.components.sidebar')->render());
        $xpath = new DOMXPath($document);
        $links = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " sidebar-link ")]');
        $movieLinks = array_filter(iterator_to_array($links), fn ($link) => $link->getAttribute('href') === route('admin.movies.index'));
        $this->assertCount(1, $movieLinks);
        $this->assertCount(0, $xpath->query('//a[@href="'.route('admin.monthly-movies.index').'"]'));
        $this->assertCount(0, $xpath->query('//a[@href="'.route('admin.genres.index').'"]'));

        $page = $this->get(route('admin.movies.index'))->assertOk();
        $page->assertSee(route('admin.monthly-movies.index'), false);
        $page->assertSee(route('admin.genres.index'), false);
    }

    public function test_header_and_footer_share_one_visible_sidebar_entry(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.view('admin.components.sidebar')->render());
        $xpath = new DOMXPath($document);
        $this->assertCount(1, $xpath->query('//a[@href="'.route('admin.header-footer.index').'"]'));
        $this->assertCount(0, $xpath->query('//a[@href="'.route('admin.header.edit').'"]'));
        $this->assertCount(0, $xpath->query('//a[@href="'.route('admin.footer.edit').'"]'));

        $page = $this->get(route('admin.header-footer.index'))->assertOk();
        $page->assertSee('Header & thông tin website', false);
        $page->assertSee(route('admin.footer.edit'), false);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
        $xpath = new DOMXPath($document);
        $this->assertCount(1, $xpath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " hf-tabs ")]//a[@aria-current="page" and @href="'.route('admin.header-footer.index').'"]'));

        $footer = $this->get(route('admin.footer.edit'))->assertOk();
        $footer->assertSee(route('admin.header-footer.index'), false);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$footer->getContent());
        $xpath = new DOMXPath($document);
        $this->assertCount(1, $xpath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " hf-tabs ")]//a[@aria-current="page" and @href="'.route('admin.footer.edit').'"]'));
    }

    public function test_header_footer_entry_shows_only_authorized_settings(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => 'staff',
            'admin_permissions' => ['dashboard.view', 'footer.manage'],
        ]));

        $this->get(route('admin.header-footer.index'))
            ->assertRedirect(route('admin.footer.edit'));
        $page = $this->get(route('admin.footer.edit'))->assertOk();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
        $xpath = new DOMXPath($document);
        $this->assertCount(1, $xpath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " hf-tabs ")]//a[@href="'.route('admin.footer.edit').'"]'));
        $this->assertCount(0, $xpath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " hf-tabs ")]//a[@href="'.route('admin.header-footer.index').'"]'));

        $this->actingAs(User::factory()->create([
            'role' => 'staff',
            'admin_permissions' => ['dashboard.view'],
        ]));
        $this->get(route('admin.header-footer.index'))->assertForbidden();
    }

    private function assertActiveMenu(string $name, string $label, array $query = []): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, $name);
        $request = Request::create('/admin/navigation-test', 'GET', $query);
        $route = clone $route;
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);
        $html = view('admin.components.sidebar')->render();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new DOMXPath($document);
        $active = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " is-active ")]');
        $this->assertCount(1, $active, $name);
        $this->assertSame($label, trim($active->item(0)->getElementsByTagName('span')->item(1)->textContent), $name);
        $this->assertSame('page', $active->item(0)->getAttribute('aria-current'), $name);
    }
}
