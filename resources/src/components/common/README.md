# Components / Common

This directory houses a set of shared Vue.js components for use within various MediaWiki features.
Components defined here are built with the [Codex Design System](https://doc.wikimedia.org/codex/latest/).

## Using a component

Add the components you need to your ResourceLoader module with the `mwComponents` option of
`CodexModule`, then read them from the generated `mwComponents.js` file:

```php
'example.module' => [
	'class' => CodexModule::class,
	'mwComponents' => [ 'MwUserLookup' ],
	...
];
```

```js
const { MwUserLookup } = require( './mwComponents.js' );
```

`CodexModule` adds the i18n messages and the module dependencies that each component needs. It
also bundles the Codex components that they use, so a module does not have to depend on the whole
`@wikimedia/codex` module for them.

## Adding a component

Put the component in this directory, then register it in
`includes/ResourceLoader/CodexModule.php`:

- `MW_COMPONENTS` — the files the component needs, relative to `resources/src`. The component
  itself goes last; anything it requires comes before it. ResourceLoader resolves a relative
  `require()` only against the package files, so every file a component requires must be listed.
- `MW_COMPONENT_CODEX_COMPONENTS` — the Codex components it uses, so that a module that does not
  otherwise use Codex gets them tree-shaken in.
- `MW_COMPONENT_MESSAGES` — the i18n message keys it uses.
- `MW_COMPONENT_MODULE_DEPENDENCIES` — only if the component needs a module that is not already
  listed there.

Then add the component to:

- `tests/jest/__mocks__/mwComponents.js`, so that Jest tests of consuming code resolve it;
- a Jest test of its own in `tests/jest/components/common/`.

## Contents

### What belongs here

Components that:
- Have MediaWiki-specific functionality, depend on MediaWiki APIs, or cover a commonly-used pattern.
- Are shared between multiple features.

Examples: a Lookup that's wired up to search MediaWiki pages, a multi-step Dialog for onboarding
people to a new feature.

### What doesn't belong here

Components that:
- Are only used in a single feature, or can't be generalized for use across features (those belong
  in feature code).
- Are basic and MediaWiki-agnostic (those belong in Codex).

Examples: a grid of Cards that display reading list items, a floating button.

## Maintenance policy

All users of a component share responsibility for maintaining that component. Those doing active
development or making feature requests should expect to do most of the work themselves. If you
cause a bug, please help fix it.

## Contributor Guidelines

### Component design

Components should align with the following guidelines:
- Components should be as generalized and as simple as possible. This will increase the usefulness
  of each component across features. Start simple, then refine or add functionality later as needed.
- A new component, or added functionality to an existing component, should be driven by a product
  need. Don't add a component simply because another version existed in the past, for example.
- A component does not need to exactly replicate the behavior of a component it is replacing, e.g.
  one from a legacy component library. Components can and should evolve over time to meet current
  needs and standards.
- Try to follow existing patterns in this library and in Codex. Examples: component APIs like props
  and slots, naming conventions, and coding patterns. This makes components easier to use and
  maintain.
- Pass props and attributes through to the Codex component that the component wraps. Set
  `inheritAttrs: false` and bind `v-bind="$attrs"` on the Codex component, so that the caller can
  use the full Codex API without this component declaring each prop. Declare a prop only where the
  component gives it a meaning of its own.
- Use native HTML validation where the browser can do the work, and emit the result through a
  `validate` event that carries a localized message, or `null` when the input is acceptable. Add a
  Vue-powered check only where it is useful beyond a single feature. Keep the number of messages
  small. The parent decides what to do with the error.

### Coding standards

- Document the use of each component via code comments in the Vue.js file.
- Follow MediaWiki's [Vue.js guidelines](https://www.mediawiki.org/wiki/Vue.js).
- Use [Codex design tokens](https://doc.wikimedia.org/codex/latest/design-tokens/overview.html) for
  styles.
