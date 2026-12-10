# ClientThirdParty Module

This module provides functionality to sync data between the main application database and a third-party sync database, and exposes read-only enrollment data to third-party integrations.

## Features

- Test database connection
- Browse available tables in sync database
- Query data from sync tables
- Sync data from third-party database to main database
- Get member information from sync database
- **[Enrollment API](#enrollment-api)** — read enrollments, principals, dependents, and summaries

---

## Table of Contents

- [Configuration](#configuration)
- [Sync API Endpoints](#api-endpoints)
  - [1. Test Connection](#1-test-connection)
  - [2. Get Tables](#2-get-tables)
  - [3. Get Table Data](#3-get-table-data)
  - [4. Sync Table Data](#4-sync-table-data)
  - [5. Full Sync](#5-full-sync)
  - [6. Get Sync Status](#6-get-sync-status)
  - [7. Get Member Data](#7-get-member-data)
- [Enrollment API](#enrollment-api)
  - [1. List Enrollments](#1-list-enrollments)
  - [2. List Principals (Categorized)](#2-list-principals-categorized)
  - [3. Show Enrollment Details](#3-show-enrollment-details)
  - [4. Read Single Principal](#4-read-single-principal)
  - [5. List Dependents](#5-list-dependents)
  - [6. Enrollment Summary](#6-enrollment-summary)
- [Error Handling](#error-handling)
- [Security](#security)

## Configuration

The sync database credentials are configured in `.env`:

```env
DB_CONNECTION_SYNC=mysql
DB_HOST_SYNC=139.59.105.57
DB_PORT_SYNC=3306
DB_DATABASE_SYNC=llibiapp_sync
DB_USERNAME_SYNC=llibiapp_cyruss
DB_PASSWORD_SYNC=!Lacson0ne
```

The database connection is configured in `config/database.php` as `mysql_sync`.

## API Endpoints

All endpoints require authentication (`auth:sanctum` middleware) and are prefixed with `/api/v1/sync/`.

### 1. Test Connection
**GET** `/api/v1/sync/test-connection`

Tests the connection to the sync database.

**Response:**
```json
{
    "success": true,
    "message": "Successfully connected to sync database",
    "database": "llibiapp_sync"
}
```

### 2. Get Tables
**GET** `/api/v1/sync/tables`

Retrieves all tables from the sync database.

**Response:**
```json
{
    "success": true,
    "tables": ["table1", "table2", ...],
    "count": 19
}
```

### 3. Get Table Data
**GET** `/api/v1/sync/tables/{table}?per_page=15&page=1`

Retrieves paginated data from a specific table.

**Parameters:**
- `table` (required): Table name
- `per_page` (optional): Items per page (default: 15)
- `page` (optional): Page number (default: 1)

**Response:**
```json
{
    "success": true,
    "data": {
        "current_page": 1,
        "data": [...],
        "per_page": 15,
        "total": 100
    }
}
```

### 4. Sync Table Data
**POST** `/api/v1/sync/tables/{table}`

Syncs data from a specific table in the sync database to the main database.

**Response:**
```json
{
    "success": true,
    "message": "Synced data from table: masterlist",
    "synced": 100,
    "failed": 0,
    "errors": []
}
```

### 5. Full Sync
**POST** `/api/v1/sync/full-sync`

Performs a full sync of all tables or specified tables.

**Body (optional):**
```json
{
    "tables": ["masterlist", "companies"]
}
```

**Response:**
```json
{
    "success": true,
    "message": "Full sync completed",
    "results": {
        "masterlist": {
            "success": true,
            "synced": 100
        },
        "companies": {
            "success": true,
            "synced": 50
        }
    }
}
```

### 6. Get Sync Status
**GET** `/api/v1/sync/status`

Gets the current sync status and database information.

**Response:**
```json
{
    "success": true,
    "status": {
        "main_database": "llibi_web_portal",
        "sync_database": "llibiapp_sync",
        "connection_active": true,
        "last_check": "2026-01-05 10:30:00"
    }
}
```

### 7. Get Member Data
**GET** `/api/v1/sync/member?member_id=ABC123`

Retrieves detailed member information from the sync database.

**Parameters:**
- `member_id` (required): Member ID to search for

**Response:**
```json
{
    "success": true,
    "data": [
        {
            "memberId": "ABC123",
            "name": "JOHN DOE",
            "company": "Sample Company",
            "roomAndBoard": "₱ 10,000.00",
            "roomAndBoard2": "5000",
            "roomAndBoard3": "2500",
            "roomAndBoardDependent": "Dependent: 5000",
            "ismbl": "Maximum Benefit Limit",
            "mbl": "₱ 100,000.00",
            "preExisting": "Covered",
            "philHealth": "Required",
            "status": "Active",
            "layer": "1",
            "dateOfInquiry": "05-Jan-2026 10:30 AM"
        }
    ]
}
```

## Usage Example

```php
// Test connection
$response = Http::withToken($token)
    ->get('http://localhost:8000/api/v1/sync/test-connection');

// Get member data
$response = Http::withToken($token)
    ->get('http://localhost:8000/api/v1/sync/member?member_id=ABC123');

// Sync a specific table
$response = Http::withToken($token)
    ->post('http://localhost:8000/api/v1/sync/tables/masterlist');
```

## Available Tables in Sync Database

- `_loa_files_status`
- `check_account_status`
- `companies`
- `companies_v2`
- `doctor_anywhere`
- `doctor_anywhere_amount`
- `doctors`
- `doctors_clinics`
- `hospitals`
- `jobs`
- `masterlist` ⭐ (Main member data)
- `masterlist_20240101`
- `partnership`
- `user_corporate`
- `web_access`

## Error Handling

All endpoints return error responses in the following format:

```json
{
    "success": false,
    "message": "Error description",
    "error": "Detailed error message"
}
```

## Security

- All routes are protected with `auth:sanctum` middleware
- Table names are validated to prevent SQL injection
- All database operations are wrapped in try-catch blocks
- Errors are logged for debugging

---

## Enrollment API

Read and write endpoints for third-party integrations to access enrollment data.

**Base URL:** `/api/v1/third-party`  
**Authentication:** `X-API-Key` with route-specific permissions.

```http
X-API-Key: <your-api-key>
```

**Credential Params (Enrollment Restriction)**

Admins can restrict one API key to multiple enrollment titles:

```json
{
  "name": "ACME HR Integration",
  "permissions": ["enrollment:read"],
  "params": {
    "enrollment_titles": [
      "Acme 2026 Enrollment",
      "Beta Group Enrollment"
    ]
  }
}
```

**Route Permissions**

- `enrollment:read` → enrollment listing/detail/summary
- `principal:list:read` → principals list/search (categorized by enrollment)
- `principal:read` → single principal read by params
- `principal:create` → create principal (provider resolved to enrollment)
- `principal:update` → update principal (provider resolved to enrollment)
- `principal:resigned:update` → required when setting `employee_end_date` / resigned transition
- `dependent:read` → dependents listing
- `dependent:create` → create dependent under principal (provider resolved)
- `dependent:update` → update dependent under principal (provider resolved)

---

### 1. List Enrollments

```
GET /api/v1/third-party/enrollments
```

Returns a paginated list of enrollments with their associated insurance provider and company.

Required permission: `enrollment:read`

**Query Parameters**

| Parameter    | Type    | Required | Description                                        | Example  |
|--------------|---------|----------|----------------------------------------------------|----------|
| `company_id` | integer | No       | Filter by company ID                               | `5`      |
| `status`     | string  | No       | Filter by enrollment status (`active`, `inactive`) | `active` |
| `per_page`   | integer | No       | Results per page — max `100`, default `15`         | `15`     |

**Success Response `200`**

```json
{
  "success": true,
  "data": [
    { "id": 1, "title": "TEST - MAXICARE", "company_id": 5, "status": "ACTIVE" }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 3,
    "per_page": 15,
    "total": 42
  }
}
```

---

### 2. List Principals (Categorized)

```
GET /api/v1/third-party/principals
```

Returns principals grouped by enrollment title, scoped by selected enrollment permissions.
Each principal record includes its `dependents` array.

Required permission: `principal:list:read`

**Query Parameters**

| Parameter           | Type    | Required | Description                                                 | Example    |
|---------------------|---------|----------|-------------------------------------------------------------|------------|
| `enrollment_title`  | string  | No       | Filter to one allowed enrollment title                      | `Acme 2026 Enrollment` |
| `enrollment_status` | string  | No       | Filter by principal's enrollment status                     | `ACTIVE`   |
| `employee_id`       | string  | No       | Exact employee ID filter                                    | `EMP-0042` |
| `search`            | string  | No       | Search by employee ID, name, and enrollment title          | `john`     |
| `per_page`          | integer | No       | Results per page — max `100`, default `20`                 | `20`       |

**Sample JSON Response `200`**

```json
{
  "success": true,
  "filters": {
    "enrollment_title": null,
    "enrollment_status": null,
    "employee_id": null,
    "search": "EMP-0042"
  },
  "data": [
    {
      "enrollment_title": "TEST - MAXICARE",
      "total": 1,
      "principals": [
        {
          "id": 10,
          "employee_id": "EMP-0042",
          "first_name": "John",
          "last_name": "Doe",
          "dependents": [
            {
              "id": 20,
              "principal_id": 10,
              "first_name": "Jane",
              "last_name": "Doe"
            }
          ]
        }
      ]
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1 }
}
```

---

### 3. Show Enrollment Details

```
GET /api/v1/third-party/enrollments/details
```

Returns the details of a single enrollment including its insurance provider and company relationships.

Required permission: `enrollment:read`

**Success Response `200`**

```json
{
  "success": true,
  "data": { "id": 1, "title": "TEST - MAXICARE", "company_id": 5, "status": "ACTIVE" }
}
```

---

### 4. Read Single Principal

```
GET /api/v1/third-party/principals/read
```

Returns one principal record by params, scoped by selected enrollment permissions.
The returned principal always includes its `dependents` array.

Required permission: `principal:read`

**Query Parameters**

| Parameter          | Type   | Required | Description                                    | Example               |
|--------------------|--------|----------|------------------------------------------------|-----------------------|
| `employee_id`      | string | Yes      | Principal employee ID                          | `EMP-0042`            |

**Success Response `200`**

```json
{
  "success": true,
  "enrollment": { "title": "TEST - MAXICARE" },
  "data": {
    "id": 10,
    "employee_id": "EMP-0042",
    "first_name": "John",
    "last_name": "Doe",
    "dependents": [
      {
        "id": 20,
        "principal_id": 10,
        "first_name": "Jane",
        "last_name": "Doe"
      }
    ]
  }
}
```

---

### 5. List Dependents

```
GET /api/v1/third-party/principals/{principalEmployeeId}/dependents
```

Returns all dependents registered under a specific principal within the given enrollment.

Required permission: `dependent:read`

**URL Parameters**

| Parameter     | Type    | Required | Description                 | Example |
|---------------|---------|----------|-----------------------------|---------|
| `principalEmployeeId` | string | Yes | Principal employee ID | `EMP-0042` |
| `provider` (query) | string | Yes | Insurance provider title | `MAXICARE` |

**Success Response `200`**

```json
{
  "success": true,
  "data": [
    { "id": 20, "principal_id": 10, "employee_id": "EMP-0042", "first_name": "Jane", "last_name": "Doe" }
  ],
  "enrollment": { "title": "TEST - MAXICARE" },
  "total": 2
}
```

---

### 6. Create Principal

```
POST /api/v1/third-party/principals
```

Uses `provider` from body; backend resolves enrollment from API key allowed enrollments.

Required permission: `principal:create`

**Create/Update Principal Variables**

| Field | Required on Create | Required on Update | Notes |
|---|---|---|---|
| `provider` | Yes | Yes | Provider title (mapped to allowed enrollment) |
| `employee_id` | Yes | No | Employee ID for principal |
| `first_name` | Yes | No | Principal first name |
| `last_name` | Yes | No | Principal last name |
| `suffix` | No | No | Optional suffix |
| `birth_date` | Yes | No | Date format `YYYY-MM-DD` |
| `gender` | No | No | Optional |
| `marital_status` | No | No | Optional |
| `email1` | Yes | No | Primary email |
| `email2` | No | No | Optional secondary email |
| `phone1` | No | No | Optional phone |
| `phone2` | No | No | Optional phone |
| `employee_start_date` | Yes | No | Employment start date (`YYYY-MM-DD`) |
| `employee_end_date` | No | Special resigned update only | Use only for resigned transition update |

Only the fields listed above are permitted for principal create/update.

**Single Payload**

```json
{
  "provider": "maxicare",
  "employee_id": "EMP-0101",
  "first_name": "JOHN",
  "last_name": "DOE",
  "suffix": "JR",
  "birth_date": "1990-01-01",
  "gender": "MALE",
  "marital_status": "SINGLE",
  "email1": "john.doe@example.com",
  "email2": "john.alt@example.com",
  "phone1": "09171234567",
  "phone2": "0281234567",
  "employee_start_date": "2022-05-01"
}
```

Example `form-data` fields (same values):

```text
provider=maxicare
employee_id=EMP-0101
first_name=JOHN
last_name=DOE
suffix=JR
birth_date=1990-01-01
gender=MALE
marital_status=SINGLE
email1=john.doe@example.com
email2=john.alt@example.com
phone1=09171234567
phone2=0281234567
employee_start_date=2022-05-01
```

Additional example:

```json
{
  "provider": "MAXICARE",
  "employee_id": "EMP-1001",
  "first_name": "JOHN",
  "last_name": "DOE",
  "birth_date": "1990-01-15",
  "email1": "john.doe@example.com",
  "employee_start_date": "2021-01-01"
}
```

**Batch Payload**

```json
{
  "data": [
    {
      "provider": "MAXICARE",
      "employee_id": "EMP-1001",
      "first_name": "JOHN",
      "last_name": "DOE",
      "birth_date": "1990-01-15",
      "email1": "john.doe@example.com",
      "employee_start_date": "2021-01-01"
    },
    {
      "provider": "PHILCARE",
      "employee_id": "EMP-1002",
      "first_name": "JANE",
      "last_name": "SMITH",
      "birth_date": "1992-03-22",
      "email1": "jane.smith@example.com",
      "employee_start_date": "2022-09-15"
    }
  ]
}
```

**Batch Insert Note**

Use `data: []` with one object per principal to insert multiple principals in one request.

**Resigned Update Example (employee_id + employee_end_date only)**

```json
{
  "provider": "MAXICARE",
  "employee_id": "EMP-1001",
  "employee_end_date": "2026-11-18"
}
```

When `employee_end_date` is provided, principal status is updated to `INACTIVE`, enrollment status is set to `RESIGNED`, and `back_date` is set to the same `employee_end_date` value.

### 7. Update Principal

```
PUT /api/v1/third-party/principals/{principalEmployeeId}
PUT /api/v1/third-party/principals
```

For batch/no-path usage, pass `employee_id` or `principal_employee_id` per item. When the employee ID is in the URL, it is not required again in the body. Raw JSON requests must set `Content-Type: application/json`.

Required permission: `principal:update`

If payload includes `employee_end_date`, credential must also include: `principal:resigned:update`

If using no-path update (`PUT /api/v1/third-party/principals`), you may send `employee_id` as the lookup key (or `principal_employee_id`).

Working single update with path ID:

`PUT /api/v1/third-party/principals/EMP-1001`

If using `PUT /api/v1/third-party/principals` (without path ID), include `employee_id` or `principal_employee_id` in the payload.

### 8. Create Dependent

```
POST /api/v1/third-party/principals/{principalEmployeeId?}/dependents
```

For batch/no-path usage, pass `principal_employee_id` per item.

Working single create with path ID:

`POST /api/v1/third-party/principals/EMP-1001/dependents`

If using `POST /api/v1/third-party/principals/dependents`, include `principal_employee_id` in payload.

### 9. Update Dependent

```
PUT /api/v1/third-party/principals/{principalEmployeeId}/dependents/{dependentId?}
```

For batch/no-path dependent id, pass `dependent_id` per item.

Working single update with full path IDs:

`PUT /api/v1/third-party/principals/EMP-1001/dependents/2001`

If route omits dependent id, include `dependent_id` in payload.

### Provider Validation Errors (`422`)

If provider is invalid or missing, response includes `allowed_providers`:

```json
{
  "success": false,
  "message": "Provider is not allowed for this API key.",
  "errors": [
    {
      "index": 0,
      "provider": "UNKNOWN_PROVIDER",
      "message": "Provider is not allowed for this API key.",
      "allowed_providers": ["MAXICARE", "PHILCARE"]
    }
  ]
}
```

Batch partial success uses `207` and returns `summary` + itemized `errors`.

### 10. Enrollment Summary

```
GET /api/v1/third-party/enrollments/summary
```

Returns quick statistics for an enrollment: total principals, total dependents, and a breakdown of principals grouped by `enrollment_status`.

Required permission: `enrollment:read`

**URL Parameters**

| Parameter | Type    | Required | Description       | Example |
|-----------|---------|----------|-------------------|---------|
| `enrollmentTitle` | string | Yes | Enrollment title (URL-encoded) | `Acme%202026%20Enrollment` |

**Success Response `200`**

```json
{
  "success": true,
  "data": {
    "enrollment": { "id": 1, "status": "active" },
    "total_principals": 35,
    "total_dependents": 12,
    "by_status": {
      "active": 30,
      "pending": 5
    }
  }
}
```

**Error Response `404`**

```json
{ "message": "No query results for model [Enrollment] 999" }
```

---

Use `GET /api/v1/third-party/principals` for categorized principal listing and `GET /api/v1/third-party/principals/read` for single principal reads by params.

---

### Enrollment API — Error Reference

| HTTP Status | Meaning                                              |
|-------------|------------------------------------------------------|
| `401`       | Unauthenticated — missing or invalid `X-API-Key`     |
| `403`       | Forbidden — API key lacks required route permission or enrollment access |
| `404`       | Record not found                                     |
| `422`       | Validation failed — see `message` for details        |
| `500`       | Internal server error                                |

