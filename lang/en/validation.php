<?php

use App\Support\ValidationAttributes;

// English messages come from the framework; this file only adds field names
// taken from the UI's labels ("Last name", not "lastname"). Laravel merges it
// over the framework's own lang/en/validation.php.
return [

    'attributes' => ValidationAttributes::for('en'),

    'category_move_target' => "This category can't be used: it is inactive or belongs to another branch. Reload the page.",
    'branch_code_locked' => "This code can't change: membership IDs already use it.",
    'equipment_expense_needs_price' => 'Enter the unit price to record the expense.',
    'equipment_source_required' => 'Choose where the stock came from.',
    'purchase_order_unavailable' => 'This purchase order is not available: it must be received, from the same supplier, with no other payment order.',
    'branch_code_needs_latin' => 'Type the branch code in Latin letters (e.g. HB): the name has none.',
    'category_code_needs_latin' => 'Type the category code in Latin letters (e.g. BALL): the name has none.',

    'join_date_before_birth' => 'The join date is before the birth date.',
    'status_change_before_birth' => 'The date of change is before the birth date.',
    'status_change_before_join' => 'The date of change is before the join date.',
    'position_other_branch' => 'This position belongs to another branch.',
    'category_other_branch' => 'This category belongs to another branch.',
    'subscription_status_required' => 'Tick at least one status.',
    'subscription_status_left' => 'A subscription never applies to players who left the club.',
    'handout_status_required' => 'Tick at least one player status.',
    'handout_status_left' => 'Nothing is handed to players who left the club.',
    'handout_piece_taken' => 'Cannot remove ":name": a player has already taken it.',
    'category_not_in_branch' => 'The category ":name" does not exist in this branch.',
    'group_other_category' => 'This group belongs to another branch or category.',
    'group_from_category_change' => 'The category changed: enter the day the player leaves their group.',

    'join_date_needed' => 'A join date or year is required.',
    'branch_required' => 'Please choose at least one branch.',

    'coach_order_from_coach_page' => "To pay a coach, use Pay on the coach's page.",
    'player_payment_kind_locked' => "A player payment keeps its type and category. To change them, cancel it from the player's page and record the right payment.",
    'transaction_already_cancelled' => 'This transaction is already cancelled.',
    'coach_payment_amount_locked' => "A coach payment uses this amount, so it cannot change. Cancel, then pay again from the coach's page.",
    'coach_payment_payee_locked' => "A coach payment uses this record, so the payee cannot change. Cancel, then pay again from the coach's page.",
    'service_payment_amount_locked' => "A service payment uses this amount, so it cannot change. Cancel, then pay again from the service's page.",
    'service_payment_payee_locked' => "A service payment uses this record, so the supplier cannot change. Cancel, then pay again from the service's page.",
    'coach_payment_type_locked' => "A coach payment uses this expense, so it stays an expense. Cancel, then pay again from the coach's page.",
    'change_none_open' => 'This player has no change owed to settle.',
    'change_amount_too_high' => 'The amount is more than the change owed (at most :max).',
    'change_more_than_due' => 'The amount is more than what the ticked lines owe (at most :max).',
    'change_not_this_player' => "These lines are not this player's.",
    'change_owed_settled' => 'Part of this change was already given back or used. Cancel that first.',
    'change_line_locked' => 'This line is part of change owed to a player: it can only be cancelled.',
    'change_source_settled' => 'This payment left change that was already given back or used. Cancel that first.',

];
