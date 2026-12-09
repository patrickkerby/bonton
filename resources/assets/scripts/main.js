// import external dependencies
import 'jquery';
import 'jszip';
import 'typeturajs';
import 'dayjs/dayjs.min.js';
import 'slick-carousel/slick/slick.min.js';
import 'slick-lightbox/dist/slick-lightbox.min.js';
import 'bootstrap-datepicker/dist/js/bootstrap-datepicker.min.js';

// WooCommerce enqueues jQuery UI Datepicker after this bundle and overwrites
// `jQuery.fn.datepicker`. Keep bootstrap-datepicker so the utility banner always
// uses the same widget/markup/CSS as on non-cart pages (see common.js).
if (typeof jQuery !== 'undefined' && jQuery.fn.datepicker && jQuery.fn.datepicker.DPGlobal) {
  window.bontonBootstrapDatepickerPlugin = jQuery.fn.datepicker;
}

// Import everything from autoload
import './autoload/**/*'

// Instagram feed: hold its per-image thumbnail requests until the feed is near the
// viewport and run them one at a time. Installed now, before the plugin's window.load.
import queueInstagramImageRequests from './util/instagramRequestQueue';
queueInstagramImageRequests();

// import local dependencies
import Router from './util/Router';
import common from './routes/common';
import home from './routes/home';
import aboutUs from './routes/about';
import cart from './routes/cart';

/** Populate Router instance with DOM routes */
const routes = new Router({
  // All pages
  common,
  // Home page
  home,
  // About Us page, note the change from about-us to aboutUs.
  aboutUs,
  // Cart page
  cart,
});

// Load Events
jQuery(document).ready(() => routes.loadEvents());
