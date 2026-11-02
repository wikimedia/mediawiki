<?php

namespace MediaWiki\PageEdit;

use MediaWiki\Content\Content;
use Wikimedia\Assert\Assert;

/**
 * This class either holds text and a content model, or a {@link Content} instance.
 *
 * @internal
 * @since 1.48
 */
class PageEditContent {

	private ?string $text = null;
	private ?string $contentModel = null;

	private ?Content $content = null;

	private function __construct() {
	}

	public static function fromText( string $text, string $contentModel ): self {
		$instance = new self();
		$instance->text = $text;
		$instance->contentModel = $contentModel;
		return $instance;
	}

	public static function fromContent( Content $content ): self {
		$instance = new self();
		$instance->content = $content;
		return $instance;
	}

	public function getText(): string {
		Assert::precondition(
			$this->text !== null,
			'This ' . __CLASS__ . ' instance does not hold text.'
		);
		return $this->text;
	}

	public function getContentModel(): string {
		Assert::precondition(
			$this->contentModel !== null,
			'This ' . __CLASS__ . ' instance does not hold a content model.'
		);
		return $this->contentModel;
	}

	public function getContentObject(): Content {
		Assert::precondition(
			$this->content !== null,
			'This ' . __CLASS__ . ' instance does not hold a content object.'
		);
		return $this->content;
	}

	public function hasContentObject(): bool {
		return $this->content !== null;
	}

}
