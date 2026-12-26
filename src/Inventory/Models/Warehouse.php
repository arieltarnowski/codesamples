<?php

namespace Samples\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/** A named place where stock lies: a depot, a van, a garage. */
class Warehouse extends Model
{
    protected $fillable = ['company_id', 'name'];
}
