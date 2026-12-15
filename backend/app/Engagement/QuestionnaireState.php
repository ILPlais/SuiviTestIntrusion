<?php

namespace App\Engagement;

use App\Enums\QuestionType;
use App\Models\PenetrationTest;
use App\Models\QuestionnaireQuestion;
use App\Models\QuestionnaireSection;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * État d'un questionnaire rempli (engagement-3) : rubriques et questions
 * affichées selon leurs conditions, avancement et sous-modules du périmètre
 * suggérés par les réponses.
 *
 * Une condition cite une question (affichée si sa réponse vaut, ou contient,
 * l'une des valeurs) ou des types de test. Une question dont la condition
 * cite une question masquée est masquée à son tour. La SPA applique les mêmes
 * règles pendant la saisie (src/utils/questionnaire.ts).
 */
final class QuestionnaireState
{
	/**
	 * Questions non masquées, par identifiant.
	 *
	 * @var array<int, QuestionnaireQuestion>
	 */
	private array $questions = [];

	/**
	 * Rubrique de chaque question.
	 *
	 * @var array<int, int>
	 */
	private array $sectionOf = [];

	/**
	 * Rubriques non masquées, par identifiant.
	 *
	 * @var array<int, QuestionnaireSection>
	 */
	private array $sections = [];

	/**
	 * Visibilités déjà calculées (« s12 », « q40 »).
	 *
	 * @var array<string, bool>
	 */
	private array $visible = [];

	/**
	 * Indexe les rubriques et les questions affichables.
	 *
	 * @param PenetrationTest $test Test dont le questionnaire est évalué.
	 * @param Collection<int, QuestionnaireSection> $sections Rubriques non masquées, questions non masquées chargées.
	 * @param array<int, mixed> $answers Valeur de chaque réponse, par question.
	 */
	public function __construct(
		private readonly PenetrationTest $test,
		Collection $sections,
		private readonly array $answers,
	) {
		foreach ($sections as $section) {
			$this->sections[$section->id] = $section;
			foreach ($section->questions as $question) {
				$this->questions[$question->id] = $question;
				$this->sectionOf[$question->id] = $section->id;
			}
		}
	}

	/**
	 * Vrai si une valeur compte comme une réponse (ni vide, ni absente).
	 *
	 * @param mixed $value Valeur enregistrée.
	 * @return bool
	 */
	public static function filled(mixed $value): bool
	{
		return ! ($value === null || $value === '' || $value === [] || $value === false);
	}

	/**
	 * Vrai si la rubrique s'affiche pour ce test.
	 *
	 * @param int $sectionId Rubrique.
	 * @return bool
	 */
	public function sectionVisible(int $sectionId): bool
	{
		$section = $this->sections[$sectionId] ?? null;

		return $section !== null && $this->resolve("s{$sectionId}", $section->condition);
	}

	/**
	 * Vrai si la question s'affiche (sa rubrique aussi).
	 *
	 * @param int $questionId Question.
	 * @return bool
	 */
	public function questionVisible(int $questionId): bool
	{
		$question = $this->questions[$questionId] ?? null;

		return $question !== null
			&& $this->sectionVisible($this->sectionOf[$questionId])
			&& $this->resolve("q{$questionId}", $question->condition);
	}

	/**
	 * Avancement : questions affichées et questions affichées répondues.
	 *
	 * @return array{answered: int, total: int}
	 */
	public function progress(): array
	{
		$total = 0;
		$answered = 0;
		foreach (array_keys($this->questions) as $id) {
			if ($this->questionVisible($id)) {
				$total++;
				$answered += self::filled($this->answers[$id] ?? null) ? 1 : 0;
			}
		}

		return ['answered' => $answered, 'total' => $total];
	}

	/**
	 * Sous-modules du périmètre suggérés par les réponses affichées : une
	 * question « oui » qui porte un sous-module, ou une option choisie qui en
	 * porte un. Chaque suggestion cite les réponses qui la motivent.
	 *
	 * @return list<array{module: string, reasons: list<string>}>
	 */
	public function suggestions(): array
	{
		/** @var array<string, list<string>> $reasons */
		$reasons = [];
		foreach ($this->questions as $id => $question) {
			$value = $this->answers[$id] ?? null;
			if (! self::filled($value) || ! $this->questionVisible($id)) {
				continue;
			}
			if ($question->suggests !== null && ($value === 'yes' || $value === true)) {
				$reasons[$question->suggests][] = $question->label;
			}
			foreach ($question->options ?? [] as $option) {
				$chosen = is_array($value) ? in_array($option['value'], $value, true) : $value === $option['value'];
				if (isset($option['suggests']) && $chosen) {
					$reasons[$option['suggests']][] = "{$question->label} {$option['label']}";
				}
			}
		}

		return array_map(fn (string $module) => ['module' => $module, 'reasons' => $reasons[$module]], array_keys($reasons));
	}

	/**
	 * Évalue une condition, avec mémoire et garde contre les cycles (une
	 * condition circulaire masque l'élément).
	 *
	 * @param string $key Élément évalué (« s12 », « q40 »).
	 * @param array<string, mixed>|null $condition Condition de l'élément.
	 * @return bool
	 */
	private function resolve(string $key, ?array $condition): bool
	{
		if (array_key_exists($key, $this->visible)) {
			return $this->visible[$key];
		}
		$this->visible[$key] = false;
		$this->visible[$key] = $this->evaluate($condition);

		return $this->visible[$key];
	}

	/**
	 * Évalue une condition d'affichage.
	 *
	 * @param array<string, mixed>|null $condition Condition (null : toujours affiché).
	 * @return bool
	 */
	private function evaluate(?array $condition): bool
	{
		if ($condition === null || $condition === []) {
			return true;
		}
		if (isset($condition['test_type'])) {
			return in_array($this->test->type->value, (array) $condition['test_type'], true);
		}
		$cited = (int) ($condition['question'] ?? 0);
		if (! $this->questionVisible($cited)) {
			return false;
		}
		$value = $this->answers[$cited] ?? null;
		$expected = array_map('strval', (array) ($condition['in'] ?? []));
		if (is_array($value)) {
			return array_intersect(array_map('strval', $value), $expected) !== [];
		}

		return self::filled($value) && in_array(is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value, $expected, true);
	}

	/**
	 * Règles de validation d'une valeur selon le type de la question.
	 *
	 * @param QuestionnaireQuestion $question Question répondue.
	 * @return list<mixed>
	 */
	public static function rules(QuestionnaireQuestion $question): array
	{
		$values = array_map(fn (array $option) => $option['value'], $question->options ?? []);

		return match ($question->answer_type) {
			QuestionType::Text => ['nullable', 'string', 'max:1000'],
			QuestionType::LongText => ['nullable', 'string', 'max:10000'],
			QuestionType::YesNo => ['nullable', 'in:yes,no'],
			QuestionType::Choice => ['nullable', 'string', Rule::in($values)],
			QuestionType::MultiChoice => ['nullable', 'array', Rule::in($values)],
			QuestionType::Number => ['nullable', 'integer', 'min:0', 'max:1000000'],
			QuestionType::Acknowledgement => ['nullable', 'boolean'],
		};
	}
}
