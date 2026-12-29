<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShoppingListItem extends Model
{
    protected $table = 'shopping_list_items';

    protected $fillable = ['shopping_list_id', 'product_id', 'product_name', 'quantity', 'unit', 'checked', 'notes'];

    protected $casts = ['quantity' => \App\Casts\Quantity::class, 'checked' => 'boolean'];

    public function list(): BelongsTo
    {
        return $this->belongsTo(ShoppingList::class, 'shopping_list_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

