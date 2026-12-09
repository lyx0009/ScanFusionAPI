# 4. Eloquent Models and Relationships: Super Admin

This section applies the models-and-relationships concepts to the current
ScanFusion API project.

## The super admin uses the `User` model

The project stores super admins in the `users` table. A super-admin account
is a `User` whose `role` value is `superadmin`; it is not a separate model or
table.

The project already has `app/Models/User.php` and its `isSuperAdmin()` method:

```php
public function isSuperAdmin(): bool
{
    return $this->role === 'superadmin';
}
```

This method checks a user's role. It is not an Eloquent relationship.
Relationships connect models through database keys, such as a `user_id`
foreign key.

## Current relationships

The current Laravel project has the `User` model and the standard framework
models/tables, but no ScanFusion feature models yet. Therefore, there are no
super-admin-specific Eloquent relationships to add at this stage.

Do not add a `SuperAdmin` model, a `super_admins` table, or guessed
`hasMany()` methods. A role by itself does not imply ownership of other
records. The super admin can be authorized to manage future resources without
those resources being owned by that account.

## Keep privileged fields out of mass assignment

The current `User` model does not include `role` or `status` in `$fillable`.
Keep that protection. Do not let a registration or profile request choose its
own role; assign public registration roles on the server and assign
`superadmin` only through trusted setup or administrative code.

For example, after authentication, this checks the current user's role:

```php
if (!$request->user()->isSuperAdmin()) {
    abort(403);
}
```

This check is only an example of authorization logic. It does not create an
Eloquent relationship, and protected API routes still need appropriate
authorization middleware or policies.

## Add relationships when feature models exist

When a ScanFusion feature is designed, decide whether its records need to
reference a user. If a record needs to track its creator, add a foreign key
such as `created_by` to that feature's migration, then define the matching
Eloquent relationship on that feature model.

For example, this is a template for a future model that has a `created_by`
column; it is not code to add to `User` before that model and column exist:

```php
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

public function creator(): BelongsTo
{
    return $this->belongsTo(User::class, 'created_by');
}
```

If the relationship should be navigable from `User`, add a corresponding
`hasMany()` method only after the actual related model exists. Use the real
model and foreign-key names rather than a generic placeholder.

Choose the foreign-key deletion behavior deliberately. For example, use
`nullOnDelete()` only when the creator column is nullable and the record
should remain after its creator is deleted. For important system records,
consider preventing user deletion instead of cascading deletion.

## Verify the super-admin role

No new migration is needed for this section. In Tinker, find a super-admin
record and call the existing method:

```bash
php artisan tinker
```

```php
$user = App\Models\User::where('role', 'superadmin')->first();
$user !== null && $user->isSuperAdmin();
```

The expression returns `true` when the database contains a super-admin user.
If it returns `false`, check that the account exists and that its `role` is
exactly `superadmin`.

## Next

Choose and define the first ScanFusion feature model and its migration. Add
relationships between `User` and that model only if the feature's data needs
to reference a user.
