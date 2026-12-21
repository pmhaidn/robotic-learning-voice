export const PHASE_LABELS = {
  boot: 'Khởi động vi điều khiển',
  menu: 'Chờ chọn môn học',
  ask: 'Đang hỏi bài',
  hint: 'Đang gợi ý',
  feedback: 'Đang chữa bài',
  result: 'Đã có kết quả',
}

export const PHASE_TITLES = {
  boot: 'Khởi động hệ thống',
  menu: 'Chọn môn học',
  ask: 'Câu hỏi',
  hint: 'Gợi ý từ Robo',
  feedback: 'Phản hồi',
  result: 'Kết quả',
}

export const OPTION_LETTERS = ['A', 'B', 'C', 'D']

export const LEVEL_LABELS = {
  1: 'Khởi động',
  2: 'Tăng tốc',
  3: 'Thử thách',
}

export function formatBytes(bytes) {
  if (!Number.isFinite(bytes)) return '—'
  if (bytes >= 1024) return `${(bytes / 1024).toFixed(2)} KB`
  return `${bytes} B`
}

export function formatNumber(value, digits = 0) {
  return Number(value).toLocaleString('vi-VN', {
    maximumFractionDigits: digits,
    minimumFractionDigits: digits,
  })
}
