<?php

namespace App\Enums;

/**
 * Type de réponse d'une question du questionnaire d'engagement (engagement-3,
 * 11.05). Le type fixe la forme de la valeur enregistrée.
 */
enum QuestionType: string
{
	/** Texte court (1 000 caractères au plus). */
	case Text = 'text';

	/** Texte long (10 000 caractères au plus). */
	case LongText = 'long_text';

	/** Oui ou non : « yes » ou « no ». */
	case YesNo = 'yes_no';

	/** Un choix parmi les options : la valeur de l'option. */
	case Choice = 'choice';

	/** Plusieurs choix : liste de valeurs d'options. */
	case MultiChoice = 'multi_choice';

	/** Nombre entier positif. */
	case Number = 'number';

	/** Prise de connaissance (clause de non-responsabilité) : vrai. */
	case Acknowledgement = 'acknowledgement';

	/**
	 * Vrai si le type propose des options.
	 *
	 * @return bool
	 */
	public function hasOptions(): bool
	{
		return $this === self::Choice || $this === self::MultiChoice;
	}
}
