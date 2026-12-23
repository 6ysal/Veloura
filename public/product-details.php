
<?php
require_once __DIR__ . '/../config/session.php';
startAppSession();

require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$productId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$productId || $productId < 1) {
    header("Location: products.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.id = :id AND p.status = 'active'
    LIMIT 1
");

$stmt->execute(["id" => $productId]);
$product = $stmt->fetch();

if (!$product) {
    http_response_code(404);
    $notFound = true;
} else {
    $notFound = false;
}

$availableStock = $notFound ? 0 : (int)$product["stock"];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= $notFound ? 'Product Not Found' : htmlspecialchars($product['name']) . ' | VELOURA' ?>
    </title>

    <link rel="stylesheet" href="assets/css/style.css?v=2">

    <link rel="stylesheet" href="assets/css/pages.css">
</head>

<body>

<?php require __DIR__ . '/partials/store-header.php'; ?>

<main class="details-page">

    <div class="breadcrumb">
        <a href="index.php">Home</a> /
        <a href="products.php">Shop</a> /
        Product Details
    </div>

    <?php if ($notFound): ?>

        <div class="not-found">
            <h1>Product Not Found</h1>
            <p>This product is unavailable or no longer exists.</p>
            <a class="back-link" href="products.php">Back to Shop</a>
        </div>

    <?php else: ?>

        <section class="details-container">

            <div class="details-image">

                <?php
                $imagePath = trim($product["image"] ?? "");
                $imageUrl = "";

                if ($imagePath !== "") {
                    if (filter_var($imagePath, FILTER_VALIDATE_URL)) {
                        $imageUrl = $imagePath;
                    } elseif (strpos($imagePath, "assets/") === 0) {
                        $imageUrl = $imagePath;
                    } else {
                        $imageUrl = "assets/images/" . basename($imagePath);
                    }
                }
                ?>

                <?php if ($imageUrl !== ""): ?>
                    <img
                        src="<?= htmlspecialchars($imageUrl) ?>"
                        alt="<?= htmlspecialchars($product["name"]) ?>"
                        data-image-fallback
                    >
                <?php endif; ?>

                <div class="details-placeholder" <?= $imageUrl !== "" ? 'hidden' : '' ?>>
                    VELOURA
                </div>

            </div>

            <div class="details-info">

                <span class="details-category">
                    <?= htmlspecialchars($product["category_name"] ?? "Beauty") ?>
                </span>

                <h1><?= htmlspecialchars($product["name"]) ?></h1>

                <div class="details-price">
                    EGP <?= number_format((float)$product["price"], 2) ?>
                </div>

                <p class="details-description">
                    <?= nl2br(htmlspecialchars($product["description"] ?? "")) ?>
                </p>

                <div class="stock-status <?= $availableStock > 0 ? 'in-stock' : 'out-stock' ?>">
                    <?= $availableStock > 0
                        ? "In Stock — {$availableStock} available"
                        : "Currently Out of Stock" ?>
                </div>

                <form action="cart.php" method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <input
                        type="hidden"
                        name="product_id"
                        value="<?= (int)$product["id"] ?>"
                    >

                    <label class="quantity-label" for="quantity">
                        Quantity
                    </label>

                    <input
                        class="quantity-input"
                        type="number"
                        id="quantity"
                        name="quantity"
                        value="1"
                        min="1"
                        max="<?= $availableStock ?>"
                        required
                        <?= $availableStock < 1 ? "disabled" : "" ?>
                    >

                    <button
                        type="submit"
                        class="add-cart-button"
                        <?= $availableStock < 1 ? "disabled" : "" ?>
                    >
                        ADD TO CART
                    </button>

                </form>

                <a href="products.php" class="back-link">
                    ← Back to Shop
                </a>

            </div>

        </section>

    <?php endif; ?>

</main>

</body>
</html>
