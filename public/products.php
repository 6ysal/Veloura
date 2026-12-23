
<?php
require_once __DIR__ . '/../config/session.php';
startAppSession();

require_once __DIR__ . '/../config/database.php';

$categoryId = filter_input(INPUT_GET, "category", FILTER_VALIDATE_INT);
$searchInput = $_GET["search"] ?? "";
$search = is_string($searchInput) ? trim(substr($searchInput, 0, 120)) : "";
$sortInput = $_GET["sort"] ?? "newest";
$sort = is_string($sortInput) ? $sortInput : "newest";

$sql = "SELECT p.*, c.name AS category_name
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.status = 'active'";

$params = [];

if ($categoryId && $categoryId > 0) {
    $sql .= " AND p.category_id = :category_id";
    $params["category_id"] = $categoryId;
}

if ($search !== "") {
    $sql .= " AND (p.name LIKE :search_name OR p.description LIKE :search_description)";
    $params["search_name"] = "%$search%";
    $params["search_description"] = "%$search%";
}

switch ($sort) {
    case "price_low":
        $sql .= " ORDER BY p.price ASC";
        break;

    case "price_high":
        $sql .= " ORDER BY p.price DESC";
        break;

    case "name":
        $sql .= " ORDER BY p.name ASC";
        break;

    default:
        $sql .= " ORDER BY p.created_at DESC";
        break;
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$categoryStmt = $pdo->query(
    "SELECT id, name FROM categories ORDER BY name ASC"
);
$categories = $categoryStmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Shop All Products | VELOURA</title>

    <link rel="stylesheet" href="assets/css/style.css?v=2">

    <link rel="stylesheet" href="assets/css/pages.css">
</head>

<body>

<?php require __DIR__ . '/partials/store-header.php'; ?>

<main class="shop-page">

    <section class="shop-heading">
        <p class="eyebrow">THE VELOURA COLLECTION</p>
        <h1>Discover Your Beauty</h1>
        <p>Explore our carefully selected collection of beauty essentials.</p>
    </section>

    <section class="shop-toolbar">

        <div class="shop-filters">
            <a href="products.php"
               class="<?= !$categoryId ? 'active' : '' ?>">
                All Products
            </a>

            <?php foreach ($categories as $category): ?>
                <a href="products.php?category=<?= (int)$category['id'] ?>"
                   class="<?= $categoryId == $category['id'] ? 'active' : '' ?>">
                    <?= htmlspecialchars($category['name']) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <form method="GET" class="shop-tools">

            <?php if ($categoryId): ?>
                <input type="hidden" name="category"
                       value="<?= (int)$categoryId ?>">
            <?php endif; ?>

            <input
                type="search"
                name="search"
                maxlength="120"
                placeholder="Search products..."
                value="<?= htmlspecialchars($search) ?>"
            >

            <select name="sort">
                <option value="newest" <?= $sort === "newest" ? "selected" : "" ?>>
                    Newest
                </option>
                <option value="price_low" <?= $sort === "price_low" ? "selected" : "" ?>>
                    Price: Low to High
                </option>
                <option value="price_high" <?= $sort === "price_high" ? "selected" : "" ?>>
                    Price: High to Low
                </option>
                <option value="name" <?= $sort === "name" ? "selected" : "" ?>>
                    Name
                </option>
            </select>

            <button type="submit">Apply</button>
        </form>

    </section>

    <p class="products-count">
        <?= count($products) ?> products found
    </p>

    <section class="products-grid">

        <?php if (count($products) > 0): ?>

            <?php foreach ($products as $product): ?>

                <a
                    class="product-card-link"
                    href="product-details.php?id=<?= (int)$product['id'] ?>"
                >

                    <article class="product-card">

                        <div class="product-image">

                            <?php
                            $imagePath = trim($product['image'] ?? '');
                            $imageUrl = '';

                            if ($imagePath !== '') {
                                if (filter_var($imagePath, FILTER_VALIDATE_URL)) {
                                    $imageUrl = $imagePath;
                                } elseif (strpos($imagePath, 'assets/') === 0) {
                                    $imageUrl = $imagePath;
                                } else {
                                    $imageUrl = 'assets/images/' . basename($imagePath);
                                }
                            }
                            ?>

                            <?php if ($imageUrl !== ''): ?>
                                <img
                                    src="<?= htmlspecialchars($imageUrl) ?>"
                                    alt="<?= htmlspecialchars($product['name']) ?>"
                                    data-image-fallback
                                >
                            <?php endif; ?>

                            <div class="image-placeholder" <?= $imageUrl !== '' ? 'hidden' : '' ?>>
                                VELOURA
                            </div>

                        </div>

                        <div class="product-info">

                            <span class="product-category">
                                <?= htmlspecialchars($product['category_name'] ?? 'Beauty') ?>
                            </span>

                            <h3><?= htmlspecialchars($product['name']) ?></h3>

                            <p class="product-description">
                                <?= htmlspecialchars($product['description'] ?? '') ?>
                            </p>

                            <div class="product-bottom">
                                <span class="product-price">
                                    EGP <?= number_format((float)$product['price'], 2) ?>
                                </span>

                                <span class="stock-label">
                                    <?= (int)$product['stock'] > 0 ? 'In Stock' : 'Out of Stock' ?>
                                </span>
                            </div>

                        </div>

                    </article>

                </a>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="empty-products">
                <h2>No products found</h2>
                <p>Try another search or category.</p>
            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
