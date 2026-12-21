// Embedded C++ Thin Client for Raspberry Pi (libcurl + espeak-ng + GPIO)
// Compile: g++ -O2 robot_edge_client.cpp -lcurl -o robot_edge
#include <curl/curl.h>
#include <cstdlib>
#include <iostream>
#include <string>

static const std::string SERVER_URL = "http://robotic.62.83.153.209.sslip.io/api/voice/agent";

static size_t WriteCallback(void* contents, size_t size, size_t nmemb, std::string* out) {
    out->append(static_cast<char*>(contents), size * nmemb);
    return size * nmemb;
}

std::string callVoiceAgent(const std::string& sttText) {
    CURL* curl = curl_easy_init();
    std::string response;
    if (!curl) return "";

    std::string jsonBody = "{\"text\":\"" + sttText + "\",\"context\":{\"screen\":\"home\"}}";
    struct curl_slist* headers = nullptr;
    headers = curl_slist_append(headers, "Content-Type: application/json");

    curl_easy_setopt(curl, CURLOPT_URL, SERVER_URL.c_str());
    curl_easy_setopt(curl, CURLOPT_HTTPHEADER, headers);
    curl_easy_setopt(curl, CURLOPT_POSTFIELDS, jsonBody.c_str());
    curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
    curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
    curl_easy_setopt(curl, CURLOPT_TIMEOUT, 15L);

    CURLcode res = curl_easy_perform(curl);
    if (res != CURLE_OK) {
        std::cerr << "[ERR] curl: " << curl_easy_strerror(res) << "\n";
    }
    curl_slist_free_all(headers);
    curl_easy_cleanup(curl);
    return response;
}

void speakTts(const std::string& text) {
    std::string cmd = "espeak-ng -v vi \"" + text + "\"";
    std::system(cmd.c_str());
}

int main() {
    curl_global_init(CURL_GLOBAL_DEFAULT);
    std::cout << "[Pi C++ Edge] Connected to " << SERVER_URL << "\n";
    std::string line;
    while (std::cout << "STT> " && std::getline(std::cin, line)) {
        if (line == "exit") break;
        if (line.empty()) continue;
        std::string res = callVoiceAgent(line);
        std::cout << "[API] " << res << "\n";
    }
    curl_global_cleanup();
    return 0;
}
