// Baseline firmware sources shown and edited in the Code tab.
import mainIno from '../../firmware/robogia_robot/robogia_robot.ino?raw'
import configH from '../../firmware/robogia_robot/config.h?raw'
import questionsH from '../../firmware/robogia_robot/questions.h?raw'
import questionsCpp from '../../firmware/robogia_robot/questions.cpp?raw'
import robotUiH from '../../firmware/robogia_robot/robot_ui.h?raw'
import robotUiCpp from '../../firmware/robogia_robot/robot_ui.cpp?raw'
import robotAudioH from '../../firmware/robogia_robot/robot_audio.h?raw'
import robotAudioCpp from '../../firmware/robogia_robot/robot_audio.cpp?raw'
import robotVoiceH from '../../firmware/robogia_robot/robot_voice.h?raw'
import robotVoiceCpp from '../../firmware/robogia_robot/robot_voice.cpp?raw'

export const FIRMWARE_FILES = [
  { name: 'robogia_robot.ino', note: 'Chương trình chính · state machine, EEPROM, UART', code: mainIno },
  { name: 'config.h', note: 'Sơ đồ chân & hằng số phần cứng', code: configH },
  { name: 'robot_ui.cpp', note: 'HD44780 4-bit, MAX7219 bit-bang, 14 frame mặt LED', code: robotUiCpp },
  { name: 'robot_ui.h', note: 'Giao diện lớp RobotUI', code: robotUiH },
  { name: 'robot_audio.cpp', note: 'Melody không chặn bằng Timer tone()', code: robotAudioCpp },
  { name: 'robot_audio.h', note: 'Giao diện lớp RobotAudio', code: robotAudioH },
  { name: 'robot_voice.cpp', note: 'Soft-UART 9600 baud gửi lệnh DFPlayer Mini trên D12', code: robotVoiceCpp },
  { name: 'robot_voice.h', note: 'Giao diện lớp RobotVoice', code: robotVoiceH },
  { name: 'questions.cpp', note: 'Ngân hàng 24 câu hỏi trong PROGMEM (tự sinh)', code: questionsCpp },
  { name: 'questions.h', note: 'Cấu trúc Question & bộ môn', code: questionsH },
]

export const BASELINE_BY_NAME = Object.fromEntries(FIRMWARE_FILES.map((file) => [file.name, file.code]))
