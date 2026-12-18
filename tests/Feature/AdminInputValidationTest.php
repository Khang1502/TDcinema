<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\StartsWithLetterOrNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class AdminInputValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_names_must_start_with_a_letter_or_digit(): void
    {
        foreach (['@Phim mới', '-Combo', '🎬 Phim', ' ', ',Diễn viên'] as $value) {
            $this->assertTrue(Validator::make(['name' => $value], [
                'name' => ['required', new StartsWithLetterOrNumber()],
            ])->fails(), $value);
        }

        foreach (['96 Phút Sinh Tử', 'Đặng Thái Sơn', 'Bắp ngọt'] as $value) {
            $this->assertTrue(Validator::make(['name' => $value], [
                'name' => ['required', new StartsWithLetterOrNumber()],
            ])->passes(), $value);
        }

        $this->assertTrue(Validator::make(['actors' => 'Diễn viên A, @Diễn viên B'], [
            'actors' => [new StartsWithLetterOrNumber(true)],
        ])->fails());
        $this->assertTrue(Validator::make(['actors' => 'Diễn viên A, Diễn viên B'], [
            'actors' => [new StartsWithLetterOrNumber(true)],
        ])->passes());
    }

    public function test_movie_and_combo_forms_reject_invalid_names_and_non_plain_numbers(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->post(route('admin.movies.store'), [
            'title' => '@Phim', 'duration' => '1e2', 'status' => 'upcoming',
        ])->assertSessionHasErrors(['title', 'duration']);
        $response = $this->get(route('admin.movies.create'))->assertOk();
        $this->assertMatchesRegularExpression('/<script type="application\/json" id="form-validation-errors">[^<]*"title"/u', $response->getContent());
        $response->assertSee('assets/css/input-validation.css', false);
        $response->assertSee('assets/js/form-validation.js', false);

        $this->post(route('admin.foods.store'), [
            'name' => '#Combo', 'price' => '1e3', 'status' => 'available',
        ])->assertSessionHasErrors(['name', 'price']);

        $this->post(route('admin.foods.store'), [
            'name' => 'Bắp rang bơ', 'price' => '89000.00', 'status' => 'available',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('food_items', ['name' => 'Bắp rang bơ']);
    }
}
