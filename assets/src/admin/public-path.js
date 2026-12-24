/**
 * Tells webpack where screen chunks live (the plugin folder can be anywhere).
 * Imported first by index.js, before any chunk is requested.
 */
/* global __webpack_public_path__: writable */
// eslint-disable-next-line no-undef, camelcase
__webpack_public_path__ = window.zestcart?.buildUrl || '';
