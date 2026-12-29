<?php

namespace Modules\Wallet;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class WalletCardMember extends Model
{
    use BelongsToFamily;

    protected $table = 'wallet_card_members';

    protected $fillable = ['family_id', 'wallet_card_id', 'user_id'];
}
