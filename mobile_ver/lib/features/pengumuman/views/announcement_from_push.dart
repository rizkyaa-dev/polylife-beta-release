import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../providers/pengumuman_provider.dart';
import 'pengumuman_list_screen.dart';

class AnnouncementFromPush extends ConsumerWidget {
  final int id;
  const AnnouncementFromPush({super.key, required this.id});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = announcementDetailProvider(id);
    final detail = ref.watch(provider);
    if (detail.asData?.value case final item?) {
      return ActivityDetailScreen(item: item);
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Pengumuman Kampus')),
      body: Center(
        child: detail.isLoading
            ? const CircularProgressIndicator()
            : detail.hasError
            ? TextButton(
                onPressed: () => ref.invalidate(provider),
                child: const Text('Gagal memuat. Coba lagi'),
              )
            : const Text('Pengumuman tidak tersedia.'),
      ),
    );
  }
}
