<?php

namespace RoosterLMS\Feedback;

defined( 'ABSPATH' ) || exit;

final class FeedbackPrompt {

	public function __construct(
		public readonly FeedbackForm $form,
		public readonly int $course_id,
		public readonly int $section_id,
		public readonly ?int $response_id,
		public readonly int $category_id = 0
	) {}

	public function point(): string {
		return $this->category_id > 0 ? 'c' . $this->category_id : (string) $this->section_id;
	}

	public function to_array(): array {
		return array(
			'form_id'     => $this->form->id,
			'unit_id'     => $this->form->unit_id,
			'course_id'   => $this->course_id,
			'section_id'  => $this->section_id,
			'category_id' => $this->category_id,
			'privacy'     => $this->form->privacy->slug(),
			'editable'    => $this->form->editable,
			'response_id' => $this->response_id,
		);
	}
}
