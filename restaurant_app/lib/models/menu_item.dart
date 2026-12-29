/// A single item available on the restaurant menu.
class MenuItem {
  const MenuItem({
    required this.id,
    required this.name,
    required this.description,
    required this.price,
    required this.category,
    required this.emoji,
    this.isVegetarian = false,
    this.isPopular = false,
    this.rating = 4.5,
    this.prepTimeMinutes = 15,
  });

  final String id;
  final String name;
  final String description;
  final double price;
  final String category;

  /// Emoji used as a lightweight, offline-safe food illustration.
  final String emoji;
  final bool isVegetarian;
  final bool isPopular;
  final double rating;
  final int prepTimeMinutes;
}
