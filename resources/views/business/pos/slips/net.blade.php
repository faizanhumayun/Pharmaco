{{--
    The same bill, quoted the way the trade quotes it: each item at its MRP
    with the trade discount taken off the line. The A4 invoice's own sheet,
    so the two never drift apart; nothing about the sale changes, and each
    line's net is what was charged for it.
--}}
@include('business.pos.slips.a4', ['asNet' => true])
