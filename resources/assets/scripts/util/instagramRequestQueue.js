/**
 * Instagram feed (WPZoom "Instagram Widget" plugin) throttle.
 *
 * On window load the plugin sends one admin-ajax request per feed image, all at once
 * (its "batch of 3" loop doesn't wait), each asking the server to regenerate thumbnails.
 * The flag is baked into the cached homepage, so every visit fires ~6 image-processing
 * PHP requests at the same moment, which saturates the 2-core / 8-worker server for
 * everyone. The images themselves already render from the page's own markup.
 *
 * Without editing the plugin, intercept its wp.ajax.post calls for that action:
 * hold them until the feed is near the viewport, then run them one at a time.
 * Everything else passes straight through to wp.ajax.post.
 */
var ACTION = 'wpzoom_instagram_get_image_async';
var FEED_SELECTOR = '.zoom-instagram-widget__items, .zoom-instagram';

export default function queueInstagramImageRequests() {
  var wp = window.wp;
  var $ = window.jQuery;
  if (!$ || !wp || !wp.ajax || typeof wp.ajax.post !== 'function' || wp.ajax.bontonQueued) {
    return;
  }

  var originalPost = wp.ajax.post;
  var queue = [];
  var running = false;
  var released = !('IntersectionObserver' in window); // no observer support: just serialize

  function runNext() {
    if (running || !released || !queue.length) {
      return;
    }
    var job = queue.shift();
    running = true;
    originalPost.apply(wp.ajax, job.args)
      .done(function () {
        job.deferred.resolveWith(this, arguments);
      })
      .fail(function () {
        job.deferred.rejectWith(this, arguments);
      })
      .always(function () {
        running = false;
        runNext();
      });
  }

  wp.ajax.post = function (action) {
    var name = typeof action === 'string' ? action : action && action.action;
    if (name !== ACTION) {
      return originalPost.apply(this, arguments);
    }
    var deferred = $.Deferred();
    queue.push({ args: Array.prototype.slice.call(arguments), deferred: deferred });
    runNext();
    return deferred.promise();
  };
  wp.ajax.bontonQueued = true;

  if (released) {
    return;
  }

  function watchFeed() {
    var feeds = document.querySelectorAll(FEED_SELECTOR);
    if (!feeds.length) {
      released = true;
      runNext();
      return;
    }
    var observer = new window.IntersectionObserver(function (entries) {
      var visible = entries.some(function (entry) {
        return entry.isIntersecting;
      });
      if (visible) {
        released = true;
        observer.disconnect();
        runNext();
      }
    }, { rootMargin: '600px 0px' });
    Array.prototype.forEach.call(feeds, function (el) {
      observer.observe(el);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', watchFeed);
  } else {
    watchFeed();
  }
}
