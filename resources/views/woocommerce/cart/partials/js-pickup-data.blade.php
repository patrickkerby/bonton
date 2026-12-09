{{-- Hidden div for passing PHP variables to cart.js --}}
<div id="pickup-details" style="display: none;">
  <div id="pickup_restriction_data">{{ $restricted_start_date_js }}</div>
  <div id="pickup_restriction_end_data">{{ $restricted_end_date_js }}</div>
  <div id="session_pickup_date">{{ $session_pickup_date_js }}</div>
  <div id="earliest_pickup_date">{{ \App\bonton_cart_earliest_pickup_date_ymd() }}</div>
  <div id="cart_lead_time_hours">{{ \App\bonton_cart_lead_time_hours() }}</div>
  <div id="long_fermentation_in_cart">{{ $long_fermentation_in_cart ? '1' : '' }}</div>
  <div id="two_days_notice_in_cart">{{ $two_days_notice_in_cart ? '1' : '' }}</div>
  @if($all_available_dates)
    <div id="available_dates_in_cart">{!! json_encode($all_available_dates) !!}</div>
  @endif
  <div id="pickup_vacation_dates_in_cart">{!! json_encode($pickup_vacation_dates) !!}</div>
  <div id="bulk_discount_blackout_dates">{!! json_encode(\App\bonton_is_wholesale_user() || !\App\Helpers\BulkPricing::program_is_on() ? [] : \App\Helpers\BulkPricing::blackout_dates_ymd()) !!}</div>
</div>
