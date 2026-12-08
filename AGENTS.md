# MageSuite_Navigation

## Overview

- Module: `MageSuite_Navigation`
- Namespace: `MageSuite\Navigation`
- Package: `creativestyle/magesuite-navigation`
- GitLab repo: `magesuite/navigation`
- Project: reusable MageSuite module
- Depends on:
  - `Magento_Catalog` (declared): category tree, category form, image uploader
  - `MageSuite_ContentConstructorFrontend` (not declared, not in composer): `Helper\Category` (product count), `Model\Component\ImageTeaser` base class, `Service\MediaResolver` (srcset)
  - `MageSuite_CategoryIcon` (composer only): category icon URL and MIME type on items
  - `MageSuite_ThemeHelpers` (not declared): `Block\Icon` in `navigation_mobile_index.xml`
  - `MageSuite_ProductTile` (composer only): `product_tile` handle for featured products in the mobile drawer
  - `Smile_ElasticsuiteCore` (not declared): `etc/elasticsuite_indices.xml` maps `url_disabled` in the category index
  - theme-creativeshop (not declared): all navigation templates (`src/MageSuite_Navigation/templates/main/*`, `offcanvas/*`) and the `navigation.main` block in its `default.xml`
- Admin config: MageSuite tab, field added to section `cc_frontend_extension` (owned by `magesuite-content-constructor-frontend`); `navigation/category/image_teaser_max_level` has no admin field
- ACL: `MageSuite_Navigation::item_list` (featured products grid controller)
- Config reader: `Helper/Configuration/Category.php` (only the image teaser level; the sort flag is read directly in the plugin)

## Summary

Backend for the MageSuite main (desktop) and offcanvas (mobile) navigation: builds a category item tree from the store root, with separate desktop (`include_in_menu`) and mobile (`include_in_mobile_navigation`) visibility, cached in its own `navigation` cache type. Categories get extra attributes for a custom target URL, a disabled URL, an image teaser (image, slogan, description, alt, CTA) and featured products picked in a grid on the category form. The mobile navigation is served as a separate AJAX endpoint `navigation/mobile/index`; the theme provides the templates.

## Features

### 1. Navigation tree and block cache

- Entry: `Block/Navigation.php` (blocks `navigation.main` in theme-creativeshop and `navigation.offcanvas` in `view/frontend/layout/navigation_mobile_index.xml`), `Service/Navigation/Builder.php`, `Model/Navigation/Item.php`
- Logic:
  - `build()` walks children of the store root category recursively; the block argument `type` = `mobile` switches the visibility attribute to `include_in_mobile_navigation`
  - children loaded with `addAttributeToSelect('*')` per category (one query per node)
  - block HTML cached in cache type `navigation` (key prefix `NAVIGATION_`, TTL 1 day) per block name, type, store, currency and customer login state; identity/tag `navigation` on every page
  - `Model/Cache/Type.php::clean()` in mode `all` also purges FPC entries tagged `navigation`
- Gotchas:
  - nothing in the module cleans the `navigation` cache on category save: menu changes show after up to 1 day or after flushing the `Navigation` cache type
  - `Magento\Staging\Model\CacheState` disables the `navigation` cache type in content staging preview (HAKA-2161)
  - core `Magento\Catalog\Plugin\Block\Topmenu` is disabled globally
  - `magesuite-navigation-mega-dropdown` plugs into `Block\Navigation` and extends `Model\Navigation\Item`; `magesuite-mobile-app` reuses the `navigation_mobile_index` handle

### 2. Mobile navigation endpoint (MGS-5309, MGS-5454)

- Entry: `Controller/Mobile/Index.php` (front name `navigation`, `etc/frontend/routes.xml`), layout `navigation_mobile_index.xml` with drawer, auth link, language and currency switchers
- Logic:
  - the page contains a `cacheable="false"` block, so Varnish/FPC does not cache it (MGS-5454)
  - `Plugin/Directory/Block/Currency/ChangeEncodedUrl.php` (`etc/frontend/di.xml`, sortOrder 10) replaces the `uenc` of the currency switch POST data with the referer, so switching currency returns to the page and not to the bare AJAX endpoint (MGS-5309)
  - layout arguments `show_category_icon*`, `show_parent_on_return_link` (KRA-32), `show_icon_on_return_link` (IPET-2868) default to `false` and are read by theme templates

### 3. Category attributes for navigation (RK-483, RK-600, RK-606)

- Entry: `Setup/InstallData.php`, `Setup/UpgradeData.php` (legacy, `setup_version` 1.0.3), `Setup/Patch/Data/AddUrlDisabledAttribute.php`, `AddImageAltAttribute.php`; form fields in `view/adminhtml/ui_component/category_form.xml`
- DB: category attributes `category_custom_url`, `url_disabled`, `include_in_mobile_navigation` (default 1, initially copied from `include_in_menu` per store by `Migration/AddIncludeInMobileDefaultValue.php`), all store scope
- Logic:
  - `Item::getUrl()`: `#` when `url_disabled`, else `category_custom_url` through `Service/Category/CustomUrlGenerator.php`, else the category URL
  - `CustomUrlGenerator`: runs CMS directives, strips control characters, keeps absolute `http(s)` and `//` URLs, prefixes everything else (incl. `javascript:`/`data:`) with the store base URL
  - `Observer/RemoveCategoriesWithDisabledUrlFromAutosuggest.php` (`etc/frontend/events.xml`, `catalog_category_collection_load_before`) hides `url_disabled` categories only for `search_ajax_suggest`
- Gotchas:
  - `catalogstaging_category_update_form.xml` (Adobe Commerce) has no `url_disabled` field

### 4. Image teaser in navigation (RK-1257, NKD-4629)

- Entry: `Model/Navigation/ImageTeaser.php` (extends the content constructor image teaser component), `Service/Mapper/CategoryMapper.php`
- Config: `navigation/category/image_teaser_max_level`, default `2`
- DB: category attributes `image_teaser`, `image_teaser_slogan`, `image_teaser_description`, `image_teaser_alt`, `image_teaser_cta_label`, `image_teaser_cta_link` (renamed from `image_teaser_headline`/`paragraph`/`button_*` in UpgradeData 1.0.3)
- Logic:
  - one slide built from the category attributes; images under `catalog/category/`, uploaded via `catalog/category_image/upload`
  - `Item::hasImageTeaser()` is false above the configured category level
- Gotchas:
  - SVG and WebP are allowed for all category image uploads (`Magento\Catalog\CategoryImageUpload` virtual type) and SVG is removed from the protected extensions list globally (`Plugin/MediaStorage/.../AllowSvgFileTypeImageForCategory.php`), not only for categories (MOV-240)
  - the fieldset is `image_teaser_fieldset` in `category_form.xml` (FC-54) but still `image_teaser` in the staging form

### 5. Featured products in navigation

- Entry: htmlContent block `Block/Adminhtml/Category/AssignFeaturedProducts.php` with grid `Block/Adminhtml/Category/Tab/FeaturedProducts.php`, AJAX grid `Controller/Adminhtml/Category/FeaturedProducts/Grid.php` (admin route `navigation`), JS `view/adminhtml/web/catalog/category/assign-featured-products.js`
- DB: category attributes `featured_products` (JSON `{productId: position}`), `featured_products_header`
- Logic:
  - frontend: `Model/Navigation/ResourceModel/FeaturedProducts.php` falls back to the store 0 value when the store value is `{}`; loads products visible in catalog and search
- Gotchas:
  - positions are stored but the product collection is not sorted by them
  - the hidden input uses `data-form-part="category_form"`, also in the staging update form

### 6. Alphabetical sorting

- Entry: `Plugin/Service/Navigation/Builder/SortItemsAlphabetically.php`, after `build`, global `etc/di.xml`, sortOrder 10
- Config: `cc_frontend_extension/configuration/sort_alphabetically`, no default (off), default scope only
- Logic: recursive sort by label transliterated to ASCII (`setlocale(LC_ALL, 'en_GB')` inside the comparator)

### 7. Active category path

- Entry: `view/frontend/layout/default.xml` block `current-category-path` (`Block/Navigation/ActiveCategory.php`) in `navigation.container.inner`
- Logic: renders a hidden span with `data-active-category-path` = current category path without the root ID, used by theme JS to highlight the active item in the cached menu

## Known inaccuracies

- `etc/module.xml` sequences only `Magento_Catalog`; `MageSuite_ContentConstructorFrontend`, `MageSuite_CategoryIcon`, `MageSuite_ThemeHelpers`, `MageSuite_ProductTile` and `Smile_ElasticsuiteCore` are used but not declared; composer also lacks `magesuite-content-constructor-frontend`
- `etc/changelog.xml` uses module id `Creativestyle_Navigation` and lists only four entries
- `Migration/AddIncludeInMobileDefaultValue.php` catches `Exception` without a leading backslash (resolves to a non-existent namespaced class, so SQL errors are not caught) and builds SQL by interpolation
- `CategoryMapper::getRawImageUrl()` has a memo check without `return`, and `ltrim()` runs before the array branch, so the array branch cannot be reached; the missing return happens to keep the shared mapper from returning a previous category's image
- `Block/Navigation/ActiveCategory.php` (frontend) takes `\Magento\Backend\Block\Template\Context`, and its template echoes the path unescaped
- `README.md` only links to a Confluence page

## Tests

- `Test/Integration/Service/Navigation/BuilderTest.php`: tree structure, mobile visibility, sorting, custom attributes, image teaser, directives in custom URLs
- `Test/Unit/Service/Category/CustomUrlGeneratorTest.php`: allowed schemes, control characters
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-navigation/Test/` (run as in `mgs-cli`)
- Not covered: block caching, featured products, currency switcher plugin, autosuggest observer
