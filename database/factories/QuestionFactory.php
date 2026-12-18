<?php

namespace Database\Factories;

use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open question with two options on a new item (factories write no events).
 *
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'work_item_id' => WorkItem::factory(),
            'asked_by' => User::factory(),
            'addressee_id' => User::factory(),
            'summary' => 'Freigeben?',
            'options' => [['id' => 'yes', 'label' => 'Ja'], ['id' => 'no', 'label' => 'Nein']],
            'state' => Question::OPEN,
        ];
    }
}
