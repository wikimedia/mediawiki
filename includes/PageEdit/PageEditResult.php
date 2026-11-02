<?php

namespace MediaWiki\PageEdit;

use MediaWiki\Content\Content;

/**
 * @internal
 * @since 1.47
 */
class PageEditResult {

	public function __construct(
		private readonly PageEditStatus $status,
		private readonly ?Content $content,
		private readonly bool $isConflict,
		private readonly ?bool $nullEdit,
		private readonly int $parentRevId,
		private readonly string $section,
		private readonly string $sectionanchor,
	) {
	}

	public function getStatus(): PageEditStatus {
		return $this->status;
	}

	/**
	 * @return Content|null This can only be null if the edit failed because the content couldn't be unserialized
	 */
	public function getContent(): ?Content {
		return $this->content;
	}

	public function isConflict(): bool {
		return $this->isConflict;
	}

	public function isNullEdit(): ?bool {
		return $this->nullEdit;
	}

	public function getParentRevId(): int {
		return $this->parentRevId;
	}

	public function getSection(): string {
		return $this->section;
	}

	public function getSectionanchor(): string {
		return $this->sectionanchor;
	}

}
