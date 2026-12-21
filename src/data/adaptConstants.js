export const COG_LEVELS = {
  nb: { key: 'nb', label: 'Nhận biết', short: 'NB', order: 0, color: '#0ea5e9' },
  th: { key: 'th', label: 'Thông hiểu', short: 'TH', order: 1, color: '#10b981' },
  vd: { key: 'vd', label: 'Vận dụng', short: 'VD', order: 2, color: '#f59e0b' },
  vdc: { key: 'vdc', label: 'Vận dụng cao', short: 'VDC', order: 3, color: '#ef4444' },
}

export const STUDENT_LEVELS = {
  yeu: { key: 'yeu', label: 'Cần củng cố (Yếu)', short: 'Yếu', mix: { nb: 50, th: 35, vd: 15, vdc: 0 } },
  tb: { key: 'tb', label: 'Trung bình', short: 'TB', mix: { nb: 35, th: 40, vd: 20, vdc: 5 } },
  kha: { key: 'kha', label: 'Khá', short: 'Khá', mix: { nb: 20, th: 35, vd: 35, vdc: 10 } },
  gioi: { key: 'gioi', label: 'Giỏi', short: 'Giỏi', mix: { nb: 10, th: 25, vd: 40, vdc: 25 } },
}
